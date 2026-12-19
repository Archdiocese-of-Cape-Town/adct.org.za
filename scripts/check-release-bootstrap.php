<?php

declare(strict_types=1);

if ($argc !== 2) {
    fwrite(STDERR, "Usage: php check-release-bootstrap.php <plugin-directory>\n");
    exit(2);
}

$pluginDirectory = rtrim($argv[1], "/\\");
$pluginFile = $pluginDirectory . DIRECTORY_SEPARATOR . 'adct-parish-intake.php';

if (! is_file($pluginFile)) {
    fwrite(STDERR, "Plugin bootstrap is missing.\n");
    exit(1);
}

// adct-parish-intake.php requires vendor-prefixed/autoload.php unconditionally, so
// this guard has to run before the bootstrap is required: without it the require
// fatals on the missing file and none of the assertions below ever run. The message
// therefore has to name the build step that produces vendor-prefixed/ (composer
// strauss, run by scripts/build-release.sh), not the file it emits, so that a
// failure points at the step to run rather than at a file to hunt for.
if (! is_file($pluginDirectory . DIRECTORY_SEPARATOR . 'vendor-prefixed' . DIRECTORY_SEPARATOR . 'autoload.php')) {
    fwrite(STDERR, "Prefixed dependencies are missing: this directory has not been through the dependency prefixing step.\n");
    fwrite(STDERR, "vendor-prefixed/autoload.php is produced by the composer strauss prefixing step in scripts/build-release.sh.\n");
    fwrite(STDERR, "Run that build (or 'composer install --no-dev' plus 'COMPOSER_VENDOR_DIR=vendor-prefixed php <strauss.phar>') before this check.\n");
    exit(1);
}

define('ABSPATH', $pluginDirectory . DIRECTORY_SEPARATOR);

function register_activation_hook($file, $callback): void
{
}

function register_deactivation_hook($file, $callback): void
{
}

require $pluginFile;

// Services are built on first use and, with no add_action(), boot() registers no
// hooks, so nothing has been constructed yet. Build every service the Context can
// build without WordPress, so that each class in the object graph is autoloaded
// from this package and its vendor-prefixed/ tree: a source file the build left
// out, or a class that only resolves unprefixed, fails here rather than on the
// live site. Context::NEEDS_WORDPRESS lists the getters that call plugins_url()
// or use $wpdb, which only a hook reaches.
$context = ADCT\ParishIntake\Plugin::context();
$builtServices = 0;

foreach ((new ReflectionClass($context))->getMethods(ReflectionMethod::IS_PUBLIC) as $getter) {
    if ($getter->isStatic() || $getter->isConstructor() || $getter->getNumberOfParameters() !== 0
        || in_array($getter->getName(), ADCT\ParishIntake\Context::NEEDS_WORDPRESS, true)
    ) {
        continue;
    }

    $getter->invoke($context);
    $builtServices++;
}

if ($builtServices === 0) {
    fwrite(STDERR, "The plugin Context exposed no services to build under plain PHP.\n");
    exit(1);
}

if (! class_exists(ADCT\ParishIntake\Autoloader::class, false)
    || ! class_exists(ADCT\ParishIntake\Plugin::class, false)
    || ! class_exists(ADCT\ParishIntake\Core\Parsing\PipelineFactory::class)
    || ! class_exists(ADCT\ParishIntake\Core\Ingestion\MimeMessageParser::class)
    || ! class_exists(ADCT\ParishIntake\Ops\ParserPage::class, false)
    || ! class_exists(ADCT\ParishIntake\Ops\ScheduledJobsPage::class, false)
    || ! class_exists(ADCT\ParishIntake\Infra\Database\Schema::class, false)
    || ! class_exists(ADCT\ParishIntake\Infra\Jobs\JobScheduler::class, false)
    || ! class_exists(ADCT\ParishIntake\Infra\Jobs\JobLock::class, false)
    || ! class_exists(ADCT\ParishIntake\Infra\Jobs\JobStateStore::class, false)
    || ! class_exists(ADCT\ParishIntake\Infra\Tokens\ActionTokenEndpoint::class)
    || ! class_exists(ADCT\ParishIntake\Infra\Tokens\ActionTokenService::class)
    || ! class_exists(ADCT\ParishIntake\Intake\Imap\ImapEngineMailbox::class)
    || ! class_exists(ADCT\ParishIntake\Intake\Imap\ImapClients::class)
    || ! class_exists(ADCT\ParishIntake\Intake\Imap\MailboxConnectionConfig::class)
    || ! class_exists(ADCT\ParishIntake\Intake\Imap\StreamTransport::class)
    || ! class_exists(ADCT\ParishIntake\Intake\Imap\MailboxSearchCriteria::class)
    || ! class_exists(ADCT\ParishIntake\Intake\Imap\RawMailMessage::class)
) {
    fwrite(STDERR, "Plugin autoloader did not load the bootstrap classes.\n");
    exit(1);
}

foreach ([
    'DI\\Container' => 'ADCT\\ParishIntake\\Dependencies\\DI\\Container',
    'Laravel\\SerializableClosure\\SerializableClosure' => 'ADCT\\ParishIntake\\Dependencies\\Laravel\\SerializableClosure\\SerializableClosure',
    'GuzzleHttp\\Psr7\\Request' => 'ADCT\\ParishIntake\\Dependencies\\GuzzleHttp\\Psr7\\Request',
    'ZBateson\\MailMimeParser\\MailMimeParser' => 'ADCT\\ParishIntake\\Dependencies\\ZBateson\\MailMimeParser\\MailMimeParser',
    'DirectoryTree\\ImapEngine\\Connection\\ImapConnection' => 'ADCT\\ParishIntake\\Dependencies\\DirectoryTree\\ImapEngine\\Connection\\ImapConnection',
    'Illuminate\\Support\\Collection' => 'ADCT\\ParishIntake\\Dependencies\\Illuminate\\Support\\Collection',
    'Carbon\\Carbon' => 'ADCT\\ParishIntake\\Dependencies\\Carbon\\Carbon',
    'Sabre\\VObject\\Reader' => 'ADCT\\ParishIntake\\Dependencies\\Sabre\\VObject\\Reader',
] as $unprefixedClass => $prefixedClass) {
    if (class_exists($unprefixedClass)) {
        fwrite(STDERR, "Unprefixed dependency class loaded from the release: {$unprefixedClass}\n");
        exit(1);
    }

    if (! class_exists($prefixedClass)) {
        fwrite(STDERR, "Prefixed dependency class did not load from the release: {$prefixedClass}\n");
        exit(1);
    }
}

$mimeMessage = (new ADCT\ParishIntake\Core\Ingestion\MimeMessageParser())->parse(
    "From: Example Parish Office <events@example.test>\r\n"
        . "Subject: Release parser check\r\n"
        . "Date: Thu, 01 Oct 2026 09:00:00 +0200\r\n"
        . "Content-Type: text/plain; charset=UTF-8\r\n"
        . "\r\n"
        . "Release parser body.",
    'release-bootstrap-check'
);

if (
    $mimeMessage->getSenderEmail() !== 'events@example.test'
    || $mimeMessage->getSubject() !== 'Release parser check'
    || $mimeMessage->getBody() !== 'Release parser body.'
) {
    fwrite(STDERR, "Release MIME parser did not decode the smoke message.\n");
    exit(1);
}

foreach ([
    ADCT\ParishIntake\Core\Ports\ClockInterface::class,
    ADCT\ParishIntake\Intake\Imap\MailboxInterface::class,
    ADCT\ParishIntake\Infra\Mail\MailerInterface::class,
    ADCT\ParishIntake\Core\Ports\AiProviderInterface::class,
] as $coreInterface) {
    if (! interface_exists($coreInterface)) {
        fwrite(STDERR, "Plugin source autoloader did not load {$coreInterface}.\n");
        exit(1);
    }
}

// Loading the classes proves nothing about reaching them. Issue #239 shipped a
// PDF extractor whose hard `use` statements named classes the prefixing step had
// renamed, so every PDF failed at runtime with a message about the file rather
// than the missing class, and this check stayed green. The PDF below is shipped
// in the package, so reading its text is the only assertion that exercises the
// adapter the way the site will.
$pdfFixture = $pluginDirectory . DIRECTORY_SEPARATOR . 'assets' . DIRECTORY_SEPARATOR
    . 'release-check' . DIRECTORY_SEPARATOR . 'two-column-bulletin.pdf';

if (! is_file($pdfFixture)) {
    fwrite(STDERR, "Release check PDF fixture is missing from the package: assets/release-check/two-column-bulletin.pdf\n");
    fwrite(STDERR, "scripts/build-release.sh copies assets/ into the package; the fixture has to be shipped for this check to mean anything.\n");
    exit(1);
}

$pdfResult = (new ADCT\ParishIntake\Intake\Pdf\PrinsFrankPdfTextExtractor())->extract(
    $pdfFixture,
    ADCT\ParishIntake\Core\Pdf\PdfExtractionLimits::defaults()
);

if ($pdfResult->status !== ADCT\ParishIntake\Core\Pdf\PdfExtractionResult::STATUS_EXTRACTED) {
    fwrite(STDERR, "Release PDF adapter did not extract text: status={$pdfResult->status} reason={$pdfResult->reason}\n");
    fwrite(STDERR, "The prefixed PDF parser must stay reachable from the release; see src/Intake/Pdf/PrinsFrankPdfTextExtractor.php.\n");
    exit(1);
}

if (trim((string) $pdfResult->text) === '') {
    fwrite(STDERR, "Release PDF adapter extracted no text from assets/release-check/two-column-bulletin.pdf.\n");
    exit(1);
}

// ADR 0031: calendar sources read through the prefixed sabre/vobject, resolved by name (ADR 0024).
$calendar = (new ADCT\ParishIntake\Intake\Feeds\IcsFeedParser(new DateTimeZone('Africa/Johannesburg')))->parse(
    "BEGIN:VCALENDAR\r\nVERSION:2.0\r\nPRODID:-//Release check//EN\r\nBEGIN:VEVENT\r\nUID:release-check@example.test\r\n"
        . "DTSTART:20990105T170000Z\r\nRRULE:FREQ=WEEKLY;BYDAY=TU\r\nSUMMARY:Release check\r\nEND:VEVENT\r\nEND:VCALENDAR\r\n",
    new DateTimeImmutable('2099-01-01 00:00:00', new DateTimeZone('UTC')),
    null
);

if (($calendar['events'][0]->fields['event_time'] ?? null) !== '19:00' || ($calendar['events'][0]->recurrence['rrule'] ?? '') === '') {
    fwrite(STDERR, "Release calendar reader did not read the smoke calendar; see src/Intake/Feeds/IcsFeedParser.php.\n");
    exit(1);
}

// The IMAP adapter extends and implements prefixed ImapEngine classes through local aliases
// (ADR 0027), so a scripted IMAP exchange is the only proof that it can reach them.
$imapRaw = "Subject: Release IMAP check\r\n\r\nBody.\r\n";
$imapScript = "* OK ready\r\nTAG1 OK login\r\n* CAPABILITY IMAP4rev1 UIDPLUS MOVE\r\nTAG2 OK caps\r\n"
    . "* OK [UIDVALIDITY 7] valid\r\nTAG3 OK select\r\n"
    . sprintf("* 1 FETCH (UID 5 RFC822.SIZE %d INTERNALDATE \"01-Oct-2026 09:00:00 +0200\" FLAGS ())\r\nTAG4 OK fetch\r\n", strlen($imapRaw))
    . sprintf("* 1 FETCH (UID 5 RFC822.SIZE %1\$d INTERNALDATE \"01-Oct-2026 09:00:00 +0200\" FLAGS () BODY[] {%1\$d}\r\n", strlen($imapRaw))
    . $imapRaw . ")\r\nTAG5 OK fetch\r\n"
    . "* OK [COPYUID 9 5 41] moved\r\nTAG6 OK move\r\n";
$imapTransport = new class ($imapScript) extends ADCT\ParishIntake\Intake\Imap\StreamTransport {
    public function __construct(private string $incoming)
    {
    }

    public function connect(ADCT\ParishIntake\Intake\Imap\MailboxConnectionConfig $config): void
    {
    }

    public function enableTls(): void
    {
    }

    public function write(string $data): void
    {
    }

    public function readLine(): string
    {
        $end = strpos($this->incoming, "\n");
        $line = $end === false ? $this->incoming : substr($this->incoming, 0, $end + 1);
        $this->incoming = (string) substr($this->incoming, strlen($line));

        return $line;
    }

    public function readBytes(int $length): string
    {
        $bytes = substr($this->incoming, 0, $length);
        $this->incoming = (string) substr($this->incoming, $length);

        return $bytes;
    }

    public function close(): void
    {
    }
};

try {
    $imapMailbox = new ADCT\ParishIntake\Intake\Imap\ImapEngineMailbox(
        new ADCT\ParishIntake\Intake\Imap\MailboxConnectionConfig(
            host: 'imap.example.test',
            port: 993,
            encryption: ADCT\ParishIntake\Intake\Imap\MailboxEncryption::SSL,
            username: 'release-check@example.test',
            password: 'release-check'
        ),
        $imapTransport
    );
    $imapMessage = $imapMailbox->fetch(5);
    $imapReceipt = $imapMailbox->moveWithReceipt(5, 'Processed');
} catch (Throwable $imapFailure) {
    fwrite(STDERR, 'Release IMAP adapter failed: ' . $imapFailure::class . ': ' . $imapFailure->getMessage() . "\n");
    fwrite(STDERR, "The prefixed ImapEngine classes must stay reachable; see src/Intake/Imap/ImapEngine.php.\n");
    exit(1);
}

if ($imapMessage->raw !== $imapRaw || $imapReceipt?->destinationUid !== 41) {
    fwrite(STDERR, "Release IMAP adapter did not read the scripted message and move receipt.\n");
    exit(1);
}

fwrite(STDOUT, "Plugin bootstrap loaded under plain PHP.\n");
fwrite(STDOUT, "Built {$builtServices} Context services from the package under plain PHP.\n");
fwrite(STDOUT, "Release PDF text extraction read the packaged fixture.\n");
fwrite(STDOUT, "Release IMAP adapter read a scripted message through the prefixed ImapEngine.\n");
fwrite(STDOUT, "Release calendar reader parsed a smoke calendar through the prefixed sabre/vobject.\n");

// The prefixing step rewrites the dependency packages under vendor-prefixed/ but
// never rewrites `use` statements inside our own src/, so a hard import of a vendor
// namespace there ships pointing at a class the release no longer defines. Issue
// #239 shipped one and every assertion above still passed, because the classes loaded
// fine until something tried to use them.
//
// Only the namespaces this plugin actually depends on are listed, so this cannot fire
// on a PHP builtin, a WordPress class, or a symbol we declare ourselves.
//
// The scan uses the PHP tokenizer rather than a text search, which is what keeps the
// supported escape hatch legal: a namespace-qualified *string* is a string literal,
// never a name token, so the runtime-resolution lists in files such as
// src/Core/Ingestion/MimeMessageParser.php are correctly ignored. Every other shape --
// `use` imports, `new X\Y`, `catch (X\Y)`, parameter and return types -- arrives as a
// T_NAME_QUALIFIED/T_NAME_FULLY_QUALIFIED token in code position and is caught.
$vendorNamespaces = [
    'PrinsFrank\\',
    'ZBateson\\',
    'DirectoryTree\\',
    'Illuminate\\',
    'Carbon\\',
    'Sabre\\',
];

$nameTokens = [T_NAME_QUALIFIED, T_NAME_FULLY_QUALIFIED];
$unprefixedReferences = [];

foreach (new RecursiveIteratorIterator(
    new RecursiveDirectoryIterator($pluginDirectory . DIRECTORY_SEPARATOR . 'src', FilesystemIterator::SKIP_DOTS)
) as $sourceFile) {
    if (! $sourceFile->isFile() || $sourceFile->getExtension() !== 'php') {
        continue;
    }

    $tokens = @token_get_all((string) file_get_contents($sourceFile->getPathname()));

    foreach ($tokens as $token) {
        if (! is_array($token) || ! in_array($token[0], $nameTokens, true)) {
            continue;
        }

        foreach ($vendorNamespaces as $vendorNamespace) {
            if (! str_starts_with($token[1], $vendorNamespace)) {
                continue;
            }

            $unprefixedReferences[] = sprintf(
                '%s line %d hard-references the unprefixed dependency namespace %s',
                str_replace($pluginDirectory . DIRECTORY_SEPARATOR, '', $sourceFile->getPathname()),
                $token[2],
                $vendorNamespace
            );
        }
    }
}

if ($unprefixedReferences !== []) {
    fwrite(STDERR, "Shipped plugin source references an unprefixed dependency namespace:\n");
    foreach ($unprefixedReferences as $reference) {
        fwrite(STDERR, "  {$reference}\n");
    }
    fwrite(STDERR, "The prefixing step does not rewrite src/, so resolve these class names at runtime (probing the unprefixed name first, then the prefixed one) as src/Core/Ingestion/MimeMessageParser.php does.\n");
    exit(1);
}

fwrite(STDOUT, "No shipped source file references an unprefixed dependency namespace.\n");