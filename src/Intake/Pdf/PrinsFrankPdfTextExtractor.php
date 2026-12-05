<?php

declare(strict_types=1);

namespace ADCT\ParishIntake\Intake\Pdf;

use ADCT\ParishIntake\Core\Pdf\ColumnAwareTextAssembler;
use ADCT\ParishIntake\Core\Pdf\PdfExtractionLimits;
use ADCT\ParishIntake\Core\Pdf\PdfExtractionResult;
use ADCT\ParishIntake\Core\Pdf\PositionedTextFragment;
use ADCT\ParishIntake\Core\Ports\StopwatchInterface;
use ADCT\ParishIntake\Core\Support\SystemStopwatch;
use Throwable;

/**
 * Reads a PDF's text layer with prinsfrank/pdfparser, within PdfExtractionLimits (cheapest check
 * first). Never throws: every failure is a PdfExtractionResult. The library is resolved by name,
 * plain then prefixed (ADR 0024, issue #239). Not final: tests replace it with small fakes.
 */
class PrinsFrankPdfTextExtractor
{
    /** @var list<string> */
    private const PDF_PARSER_CLASSES = [
        'PrinsFrank\\PdfParser\\PdfParser',
        'ADCT\\ParishIntake\\Dependencies\\PrinsFrank\\PdfParser\\PdfParser',
    ];

    /** @var list<string> The library's exception, which marks a file as unparseable rather than unreadable. */
    private const PDF_PARSER_EXCEPTION_CLASSES = [
        'PrinsFrank\\PdfParser\\Exception\\PdfParserException',
        'ADCT\\ParishIntake\\Dependencies\\PrinsFrank\\PdfParser\\Exception\\PdfParserException',
    ];

    public function __construct(
        private readonly ColumnAwareTextAssembler $assembler = new ColumnAwareTextAssembler(),
        private readonly ?StopwatchInterface $stopwatch = null,
    ) {
    }

    /** The library parses lazily, so the stopwatch is checked after each stage. */
    public function extract(string $absolutePath, PdfExtractionLimits $limits): PdfExtractionResult
    {
        $size = $this->sizeOf($absolutePath);

        if ($size === null) {
            return PdfExtractionResult::failed('The attachment could not be read from storage.');
        }

        if ($size > $limits->maxBytes) {
            return PdfExtractionResult::skippedSize($size, $limits->maxBytes);
        }

        $stopwatch = $this->stopwatch ?? new SystemStopwatch();

        $parserClass = $this->resolveClass(self::PDF_PARSER_CLASSES);

        if ($parserClass === null) {
            return PdfExtractionResult::failed('The PDF parser is not available in this installation.');
        }

        try {
            // `false` streams the file from disk instead of loading it whole,
            // which keeps peak memory inside the host's 256M limit.
            $document = (new $parserClass())->parseFile($absolutePath, false);
        } catch (Throwable $throwable) {
            return $this->failure($throwable);
        }

        if ($stopwatch->elapsedSeconds() > $limits->timeBudgetSeconds) {
            return PdfExtractionResult::skippedTimeout(0, $limits->timeBudgetSeconds);
        }

        try {
            $pages = $document->getPages();
        } catch (Throwable $throwable) {
            return $this->failure($throwable);
        }

        $pageCount = count($pages);

        if ($pageCount > $limits->maxPages) {
            return PdfExtractionResult::skippedPageLimit($pageCount, $limits->maxPages);
        }

        if ($stopwatch->elapsedSeconds() > $limits->timeBudgetSeconds) {
            return PdfExtractionResult::skippedTimeout($pageCount, $limits->timeBudgetSeconds);
        }

        $texts = [];

        try {
            foreach ($pages as $page) {
                $text = $this->pageText($page);

                if (trim($text) !== '') {
                    $texts[] = $text;
                }

                if ($stopwatch->elapsedSeconds() > $limits->timeBudgetSeconds) {
                    return PdfExtractionResult::skippedTimeout($pageCount, $limits->timeBudgetSeconds);
                }
            }
        } catch (Throwable $throwable) {
            return $this->failure($throwable, $pageCount);
        }

        $text = trim(implode("\n\n", $texts));

        return $text === ''
            ? PdfExtractionResult::noTextLayer($pageCount)
            : PdfExtractionResult::extracted($text, $pageCount);
    }

    private function sizeOf(string $absolutePath): ?int
    {
        if (! is_file($absolutePath) || ! is_readable($absolutePath)) {
            return null;
        }

        $size = @filesize($absolutePath);

        return $size === false ? null : $size;
    }

    /**
     * @param object $page  A page decorator from the library.
     */
    private function pageText(object $page): string
    {
        $fragments = [];

        foreach ($page->getPositionedTextElements() as $element) {
            $matrix = $element->absoluteMatrix;
            $fragments[] = new PositionedTextFragment(
                $element->getText($page),
                $matrix->offsetX,
                $matrix->offsetY,
                $element->getHeight(),
                $this->widthOf($element, $page),
                $this->angleOf($matrix),
            );
        }

        $assembled = $this->assembler->assemble($fragments);

        if ($assembled !== '') {
            return $assembled;
        }

        // The positioned pass can miss text the library still reads; fall back rather than lose the page.
        return trim($page->getText());
    }

    /**
     * The run's advance width, which tells the assembler where a cell ends. 0.0 means unknown
     * (turned runs report about zero; the assembler then estimates from text length).
     *
     * @param object $element  A positioned text element from the library.
     * @param object $page  The page the run belongs to.
     */
    private function widthOf(object $element, object $page): float
    {
        try {
            $font = $element->getFont($page);

            // Without a width array the library charges a whole em per character, which swallows gutters.
            if ($font->getWidths() === null) {
                return 0.0;
            }

            $width = $element->getAdvanceWidth($font);
        } catch (Throwable) {
            // Missing or unmappable font.
            return 0.0;
        }

        return is_finite($width) ? max(0.0, $width) : 0.0;
    }

    /**
     * Baseline angle in degrees counter-clockwise, from the matrix's (a, b); atan2 gives (-180, 180].
     *
     * @param object $matrix  A text matrix from the library.
     */
    private function angleOf(object $matrix): float
    {
        return rad2deg(atan2($matrix->shearX, $matrix->scaleX));
    }

    /**
     * @param list<string> $candidates
     *
     * @return class-string|null
     */
    private function resolveClass(array $candidates): ?string
    {
        foreach ($candidates as $candidate) {
            if (class_exists($candidate)) {
                return $candidate;
            }
        }

        return null;
    }

    private function failure(Throwable $throwable, int $pageCount = 0): PdfExtractionResult
    {
        $exceptionClass = $this->resolveClass(self::PDF_PARSER_EXCEPTION_CLASSES);

        $reason = $exceptionClass !== null && $throwable instanceof $exceptionClass
            ? 'The file could not be parsed as a PDF.'
            : 'The file could not be read as a PDF.';

        return PdfExtractionResult::failed($reason, $pageCount);
    }
}