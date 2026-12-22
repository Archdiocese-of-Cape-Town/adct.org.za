<?php

declare(strict_types=1);

namespace {
    require_once __DIR__ . '/../../../Support/WordPressStubs.php';
    require_once __DIR__ . '/../../../Support/ReviewAttachmentStubs.php';
}

namespace ADCT\ParishIntake\Tests\Unit\Review\Attachments {

    use ADCT\ParishIntake\Review\Attachments\OcrControl;
    use PHPUnit\Framework\TestCase;

    /**
     * Both surfaces render their control through this one renderer, so these
     * tests are as much about the data attributes the module binds to as about
     * escaping.
     */
    final class OcrControlTest extends TestCase
    {
        private const SCRIPT_URL = 'https://adct.org.za/wp-content/plugins/adct-parish-intake/assets/ocr.js';
        private const SETTINGS_SCRIPT_URL = 'https://adct.org.za/wp-content/plugins/adct-parish-intake/assets/ocr-settings.js';
        private const STYLE_URL = 'https://adct.org.za/wp-content/plugins/adct-parish-intake/assets/ocr.css';

        public function testTheControlCarriesTheImageUrlAndTargetTheModuleBindsTo(): void
        {
            $html = $this->control()->render('https://adct.org.za/?adct_token_image=11', 'adct_edit_description');

            self::assertStringContainsString('data-adct-ocr', $html);
            self::assertStringContainsString('data-image-url="https://adct.org.za/?adct_token_image=11"', $html);
            self::assertStringContainsString('data-target="adct_edit_description"', $html);
        }

        public function testTheControlShowsThePosterSoTheReviewerCanReadItThemselves(): void
        {
            $html = $this->control()->render('https://adct.org.za/?adct_token_image=11', 'adct_edit_description');

            self::assertStringContainsString('<img class="adct-ocr__preview"', $html);
            self::assertStringContainsString('src="https://adct.org.za/?adct_token_image=11"', $html);
            self::assertStringContainsString('alt="Event poster"', $html);
        }

        public function testTheTriggerIsAButtonThatDoesNotSubmitAnyForm(): void
        {
            $html = $this->control()->render('https://adct.org.za/image', 'target');

            // The control lives inside a form that posts the decision, so the
            // trigger must never submit it.
            self::assertStringContainsString('type="button"', $html);
        }

        public function testTheStatusRegionIsAnnouncedToAssistiveTechnology(): void
        {
            $html = $this->control()->render('https://adct.org.za/image', 'target');

            self::assertStringContainsString('role="status"', $html);
            self::assertStringContainsString('aria-live="polite"', $html);
        }

        public function testProgressIsAnnouncedRatherThanOnlyColoured(): void
        {
            $html = $this->control()->render('https://adct.org.za/image', 'target');

            self::assertStringContainsString('aria-label="', $html);
        }

        public function testAnImageUrlCannotBreakOutOfItsAttribute(): void
        {
            $html = $this->control()->render('https://adct.org.za/"><script>alert(1)</script>', 'target');

            self::assertStringNotContainsString('<script>', $html);
            self::assertStringContainsString('&lt;script&gt;', $html);
        }

        public function testATargetIdCannotBreakOutOfItsAttribute(): void
        {
            $html = $this->control()->render('https://adct.org.za/image', 'a" onmouseover="alert(1)');

            self::assertStringNotContainsString('onmouseover="alert(1)"', $html);
            self::assertStringContainsString('data-target="a&quot;', $html);
        }

        public function testALabelCannotBreakOutOfItsAttribute(): void
        {
            $html = $this->control()->render('https://adct.org.za/image', 'target', 'Poster"><b>x</b>');

            self::assertStringNotContainsString('<b>', $html);
            self::assertStringContainsString('&lt;b&gt;', $html);
        }

        public function testTheDefaultLabelIsUsedWhenNoneIsGiven(): void
        {
            $html = $this->control()->render('https://adct.org.za/image', 'target');

            self::assertStringContainsString('aria-label="Read the text on this poster"', $html);
        }

        public function testASuppliedLabelReplacesTheDefault(): void
        {
            $html = $this->control()->render('https://adct.org.za/image', 'target', 'Poster for the family Mass');

            self::assertStringContainsString('aria-label="Poster for the family Mass"', $html);
            self::assertStringNotContainsString('aria-label="Read the text on this poster"', $html);
        }

        public function testTheHeadTagsLoadTheModuleAndItsStyles(): void
        {
            $tags = $this->control()->headTags();

            self::assertStringContainsString('<script src="' . self::SCRIPT_URL . '" defer></script>', $tags);
            self::assertStringContainsString('<link rel="stylesheet" href="' . self::STYLE_URL . '">', $tags);
        }

        public function testTheModuleIsDeferredSoItNeverBlocksThePage(): void
        {
            self::assertStringContainsString('defer', $this->control()->headTags());
        }

        public function testTheHeadTagsCarryNoVersionSoTheyCannotBeStale(): void
        {
            // WordPress does not version these tags on the standalone token
            // pages, so a version query would be the only cache-buster available.
            self::assertStringNotContainsString('ver=', $this->control()->headTags());
        }

        public function testTheHeadTagsEscapeTheAssetUrls(): void
        {
            $tags = (new OcrControl(
                'https://adct.org.za/"><b>x</b>.js',
                self::STYLE_URL,
                self::SETTINGS_SCRIPT_URL
            ))->headTags();

            self::assertStringNotContainsString('<b>', $tags);
            self::assertStringContainsString('&lt;b&gt;', $tags);
        }

        public function testTheSettingsScriptUrlIsEscapedToo(): void
        {
            $tags = (new OcrControl(
                self::SCRIPT_URL,
                self::STYLE_URL,
                'https://adct.org.za/"><b>x</b>.js'
            ))->headTags();

            self::assertStringNotContainsString('<b>', $tags);
            self::assertStringContainsString('&lt;b&gt;', $tags);
        }

        public function testTheControlRendersNoInlineScriptOrHandler(): void
        {
            $html = $this->control()->render('https://adct.org.za/image', 'target');

            // The token pages emit no wp_head(), so an inline handler would be
            // the only thing keeping the control alive there. Keeping the
            // markup inert means the module is the single thing to get right.
            self::assertStringNotContainsString('onclick', $html);
            self::assertStringNotContainsString('javascript:', $html);
        }

        public function testTheControlDoesNotEmbedTheImageItself(): void
        {
            $html = $this->control()->render('https://adct.org.za/image', 'target');

            // The bytes are served by the endpoint, never inlined as a data URI,
            // so the reviewer's browser fetches them only for this session.
            self::assertStringNotContainsString('data:image', $html);
        }

        public function testTheHeadTagsLoadTheSettingsModuleBeforeTheModuleThatNeedsIt(): void
        {
            $tags = $this->control()->headTags();

            // Both are deferred, which preserves the order they are written in.
            // If the OCR module ever ran first it would find no layout list and
            // silently do nothing on every poster.
            $settings = strpos($tags, self::SETTINGS_SCRIPT_URL);
            $module = strpos($tags, self::SCRIPT_URL);

            self::assertIsInt($settings);
            self::assertIsInt($module);
            self::assertLessThan($module, $settings);
        }

        public function testTheSettingsPanelIsOfferedOnEveryControl(): void
        {
            $html = $this->control()->render('https://adct.org.za/image', 'target');

            self::assertStringContainsString('data-adct-ocr-settings', $html);
            self::assertStringContainsString('data-adct-ocr-layout', $html);
            self::assertStringContainsString('data-adct-ocr-confidence', $html);
        }

        public function testTheSettingsPanelIsGroupedAndLabelledForAssistiveTechnology(): void
        {
            $html = $this->control()->render('https://adct.org.za/image', 'target');

            self::assertStringContainsString('<fieldset', $html);
            self::assertStringContainsString('<legend', $html);
            self::assertStringContainsString('Reading settings', $html);
        }

        public function testEverySettingHasItsOwnVisibleLabel(): void
        {
            $html = $this->control()->render('https://adct.org.za/image', 'target');

            // A label pointing at the control, and an id for the label to point
            // at. The placeholder text alone is not a label.
            self::assertStringContainsString('for="adct-ocr-settings-target-layout"', $html);
            self::assertStringContainsString('id="adct-ocr-settings-target-layout"', $html);
            self::assertStringContainsString('for="adct-ocr-settings-target-confidence"', $html);
            self::assertStringContainsString('id="adct-ocr-settings-target-confidence"', $html);
        }

        public function testTheLayoutChoicesAreOfferedInPlainWordsRatherThanTesseractNumbers(): void
        {
            $html = $this->control()->render('https://adct.org.za/image', 'target');

            self::assertStringContainsString('Automatic', $html);
            self::assertStringContainsString('One tall column', $html);
            self::assertStringContainsString('A single line', $html);

            // The PSM numbers belong in the markup for the module, not as the
            // visible text of an option. They are still reachable, as a tooltip
            // and a title on the select itself, for anyone who wants them.
            foreach (['3', '11', '4', '6', '7', '8', '10'] as $psm) {
                self::assertStringNotContainsString('>' . $psm . '<', $html);
            }
        }

        public function testTheSettingsAreFoldedAwaySoAReviewerNeverHasToDealWithThem(): void
        {
            $html = $this->control()->render('https://adct.org.za/image', 'target');

            // A native <details> element: folded away with no script at all,
            // and still expandable when the browser's own scripting is off.
            self::assertStringContainsString('<details', $html);
            self::assertStringContainsString('<summary', $html);
            self::assertStringNotContainsString('<details open', $html);
        }

        public function testTheDisclosureIsLabelledAsAdvancedRatherThanAsSomethingToRead(): void
        {
            $html = $this->control()->render('https://adct.org.za/image', 'target');

            self::assertStringContainsString('Advanced', $html);
        }

        public function testEachLayoutShowsTheNumberBehindItSoTheChoiceCanBeLookedUp(): void
        {
            $html = $this->control()->render('https://adct.org.za/image', 'target');

            // A parish secretary may not know what PSM 11 means, but an archivist
            // or a future maintainer will, and the title is where they look.
            // This is also what makes the settings defensible rather than a
            // black box: nothing is hidden, it is just out of the way.
            self::assertStringContainsString('title="Automatic — works for most posters — Tesseract PSM 3"', $html);
            self::assertStringContainsString('title="Words spread across the page — Tesseract PSM 11"', $html);
            self::assertStringContainsString('title="A single character — Tesseract PSM 10"', $html);
        }

        public function testTheTooltipOnAnOptionRestatesTheLabelItCarries(): void
        {
            $html = $this->control()->render('https://adct.org.za/image', 'target');

            // A tooltip that paraphrases the option it belongs to is worse than
            // no tooltip: it looks authoritative and can quietly disagree with
            // what the reviewer is looking at. The title is the label plus the
            // number, and nothing else.
            preg_match_all('/<option value="[a-z]+" data-psm="(\d+)" title="([^"]*)">([^<]*)<\/option>/', $html, $options, PREG_SET_ORDER);

            self::assertNotEmpty($options, 'The layout select rendered no options.');

            foreach ($options as $option) {
                $title = html_entity_decode($option[2], ENT_QUOTES, 'UTF-8');

                self::assertStringStartsWith($option[3], $title);
                self::assertStringEndsWith('Tesseract PSM ' . $option[1], $title);
            }
        }

        public function testTheSelectItselfCarriesTheCurrentNumberForPeopleWhoDoNotOpenThePanel(): void
        {
            $html = $this->control()->render('https://adct.org.za/image', 'target');

            // The disclosure is closed by default, so the number has to be on
            // the summary too. A native tooltip via `title` works without any
            // scripting and is announced as a description by screen readers.
            self::assertStringContainsString('data-adct-ocr-summary', $html);
            self::assertStringContainsString('Tesseract PSM', $html);
        }

        public function testAutomaticIsTheFirstLayoutSoAnUntouchedControlBehavesAsItAlwaysHas(): void
        {
            $html = $this->control()->render('https://adct.org.za/image', 'target');

            $selected = strpos($html, '<option value="auto"');
            $other = strpos($html, '<option value="sparse"');

            self::assertIsInt($selected);
            self::assertIsInt($other);
            self::assertLessThan($other, $selected);
        }

        public function testTheConfidenceSliderStartsAtZeroSoNothingIsHiddenByDefault(): void
        {
            $html = $this->control()->render('https://adct.org.za/image', 'target');

            self::assertStringContainsString('type="range"', $html);
            self::assertStringContainsString('min="0"', $html);
            self::assertStringContainsString('max="100"', $html);
            self::assertStringContainsString('value="0"', $html);
        }

        public function testTheCurrentChoiceIsSpelledOutInWordsBeneathTheControls(): void
        {
            $html = $this->control()->render('https://adct.org.za/image', 'target');

            // A reviewer who does not recognise "sparse text" needs a sentence
            // saying what the page is now being read as.
            self::assertStringContainsString('data-adct-ocr-readout', $html);
        }

        public function testThePanelSaysItIsOptionalSoNobodyFeelsTheyMustUseIt(): void
        {
            $html = $this->control()->render('https://adct.org.za/image', 'target');

            self::assertStringContainsString('Optional', $html);
            self::assertStringContainsString('Leave these alone', $html);
        }

        public function testTwoPostersOnOnePageGetIndependentSettings(): void
        {
            $html = $this->control()->render('https://adct.org.za/one', 'adct-ocr-result-11')
                . $this->control()->render('https://adct.org.za/two', 'adct-ocr-result-12');

            // The Manual parser lists every unread image at once, so duplicate
            // ids would cross-wire one poster's slider to another's target.
            self::assertStringContainsString('id="adct-ocr-settings-adct-ocr-result-11-layout"', $html);
            self::assertStringContainsString('id="adct-ocr-settings-adct-ocr-result-12-layout"', $html);
        }

        public function testATargetNameCannotBreakOutOfTheGeneratedIds(): void
        {
            $html = $this->control()->render('https://adct.org.za/image', 'a" onmouseover="alert(1)');

            // The target is escaped for its own attribute, and the ids derived
            // from it are reduced to safe characters as well.
            self::assertStringNotContainsString('onmouseover="alert(1)"', $html);
            self::assertStringContainsString('id="adct-ocr-settings-a-onmouseover-alert-1-layout"', $html);
        }

        public function testTheSettingsPanelRendersNoInlineHandlerOrScript(): void
        {
            $html = $this->control()->render('https://adct.org.za/image', 'target');

            self::assertStringNotContainsString('onchange', $html);
            self::assertStringNotContainsString('oninput', $html);
            self::assertStringNotContainsString('<script', $html);
        }

        public function testTheSettingsPanelStoresNothingSoItCannotLeakAPreference(): void
        {
            $html = $this->control()->render('https://adct.org.za/image', 'target');

            // No hidden input: nothing the reviewer picks is submitted with the
            // decision, and nothing is written anywhere (ADR 0018).
            self::assertStringNotContainsString('type="hidden"', $html);
        }

        public function testTheMarkupAndTheScriptAgreeOnEveryLayout(): void
        {
            $html = $this->control()->render('https://adct.org.za/image', 'target');

            preg_match_all(
                '/<option value="([a-z]+)" data-psm="(\d+)" title="([^"]*)">([^<]*)<\/option>/',
                $html,
                $found,
                PREG_SET_ORDER
            );

            self::assertNotEmpty($found, 'The layout select rendered no options.');

            $fromMarkup = [];

            foreach ($found as $option) {
                $fromMarkup[$option[1]] = $option[2];
            }

            // The renderer writes the PSM values, and ocr-settings.js maps the
            // chosen name back to one. If the two lists drift, a reviewer picks
            // a layout and the poster is read with somebody else's setting.
            $module = file_get_contents(__DIR__ . '/../../../../assets/ocr-settings.js');

            self::assertIsString($module, 'assets/ocr-settings.js could not be read.');

            foreach ($fromMarkup as $value => $psm) {
                $pattern = "/value: '" . preg_quote($value, '/') . "', psm: '" . preg_quote($psm, '/') . "'/";

                self::assertMatchesRegularExpression(
                    $pattern,
                    $module,
                    sprintf('ocr-settings.js has no PSM %s for the "%s" layout.', $psm, $value)
                );
            }

            // The label too, not just the number. The readout and the
            // disclosure's tooltip are written by ocr-settings.js and quote
            // these labels back to the reviewer, so a label that drifts between
            // the two lists would have the summary naming a layout that is not
            // the one on screen. The regex above only reaches psm, so match the
            // label separately.
            foreach ($found as $option) {
                $label = $option[4];
                $title = $option[3];

                self::assertStringEndsWith('— Tesseract PSM ' . $option[2], $title);
                self::assertStringStartsWith($label, $title);

                $pattern = "/value: '" . preg_quote($option[1], '/') . "', psm: '"
                    . preg_quote($option[2], '/') . "', label: '"
                    . preg_quote(html_entity_decode($label, ENT_QUOTES, 'UTF-8'), '/') . "'/";

                self::assertMatchesRegularExpression(
                    $pattern,
                    $module,
                    sprintf(
                        'ocr-settings.js does not label the "%s" layout as the markup shows it: %s',
                        $option[1],
                        $label
                    )
                );
            }
        }

        public function testTheAdminScreensLoadTheSettingsModuleAsADependencyOfTheReader(): void
        {
            // ocr.js reads AdctOcrSettings when it starts; enqueued first or alone, it bailed out silently.
            $GLOBALS['adct_test_scripts'] = [];
            $GLOBALS['adct_test_styles'] = [];

            $this->control()->enqueue('9');

            $scripts = array_column($GLOBALS['adct_test_scripts'], null, 'handle');
            self::assertSame(self::SETTINGS_SCRIPT_URL, $scripts['adct-parish-intake-ocr-settings']['src']);
            self::assertSame(self::SCRIPT_URL, $scripts['adct-parish-intake-ocr']['src']);
            self::assertSame(['adct-parish-intake-ocr-settings'], $scripts['adct-parish-intake-ocr']['deps']);
            self::assertSame(
                ['adct-parish-intake-ocr-settings', 'adct-parish-intake-ocr'],
                array_column($GLOBALS['adct_test_scripts'], 'handle')
            );
            self::assertSame([['handle' => 'adct-parish-intake-ocr', 'src' => self::STYLE_URL, 'deps' => [], 'version' => '9']], $GLOBALS['adct_test_styles']);
        }

        /** Fix: whole-origin jsDelivr and 'self' script sources let any jsDelivr package or same-origin JSONP run on the token page. */
        public function testTheContentSecurityPolicyAllowsOnlyWhatTheControlLoads(): void
        {
            $tesseract = 'https://cdn.jsdelivr.net/npm/tesseract.js@5.1.1/dist/ https://cdn.jsdelivr.net/npm/tesseract.js-core@5.1.1/';
            self::assertSame([
                'img-src' => "'self'",
                'style-src' => self::STYLE_URL,
                'script-src' => self::SETTINGS_SCRIPT_URL . ' ' . self::SCRIPT_URL . ' ' . $tesseract . " 'wasm-unsafe-eval'",
                'worker-src' => 'blob:',
                'connect-src' => "'self' " . $tesseract . ' https://cdn.jsdelivr.net/npm/@tesseract.js-data/eng@1.0.0/',
            ], $this->control()->contentSecurityPolicy('https://adct.org.za/?adct_action_token=1'));
        }

        public function testAssetsAreNamedByFileWithoutTheirQueryAndRelativeOnesResolveAgainstThePage(): void
        {
            $control = new OcrControl(
                'https://static.example.net/assets/ocr.js?ver=3',
                'https://static.example.net:8443/assets/ocr.css',
                '/wp-content/plugins/adct-parish-intake/assets/ocr-settings.js'
            );

            $policy = $control->contentSecurityPolicy('https://adct.org.za/?adct_action_token=1');

            self::assertSame('https://static.example.net:8443/assets/ocr.css', $policy['style-src']);
            self::assertStringStartsWith(
                'https://adct.org.za/wp-content/plugins/adct-parish-intake/assets/ocr-settings.js https://static.example.net/assets/ocr.js https://cdn.jsdelivr.net/npm/',
                $policy['script-src']
            );
            self::assertStringNotContainsString("'self'", $policy['script-src']);
        }

        public function testEveryPathTheReaderFetchesFromIsAllowedByThePolicyAndTheLibraryIsPinnedByIntegrity(): void
        {
            $module = (string) file_get_contents(dirname(__DIR__, 4) . '/assets/ocr.js');
            preg_match("#var TESSERACT_VERSION = '([^']+)';#", $module, $version);
            preg_match("#var CORE_PATH = '([^']+)';#", $module, $core);
            preg_match("#var LANG_PATH = '([^']+)';#", $module, $lang);
            self::assertCount(2, $version);
            self::assertCount(2, $core);
            self::assertCount(2, $lang);
            $policy = $this->control()->contentSecurityPolicy('https://adct.org.za/');
            $allows = static function (string $directive, string $url) use ($policy): bool {
                foreach (explode(' ', $policy[$directive]) as $source) {
                    if (str_ends_with($source, '/') && str_starts_with($url, $source)) {
                        return true;
                    }
                }
                return false;
            };

            self::assertTrue($allows('script-src', 'https://cdn.jsdelivr.net/npm/tesseract.js@' . $version[1] . '/dist/tesseract.min.js'));
            self::assertTrue($allows('script-src', 'https://cdn.jsdelivr.net/npm/tesseract.js@' . $version[1] . '/dist/worker.min.js'));
            self::assertTrue($allows('script-src', $core[1] . '/tesseract-core-simd-lstm.wasm.js'));
            self::assertTrue($allows('connect-src', $lang[1] . '/eng.traineddata.gz'));
            self::assertFalse($allows('script-src', 'https://cdn.jsdelivr.net/npm/anything/x.js'));
            self::assertMatchesRegularExpression("#var TESSERACT_INTEGRITY = 'sha384-[A-Za-z0-9+/]{64}';#", $module);
            self::assertStringContainsString('element.integrity = TESSERACT_INTEGRITY;', $module);
            self::assertStringContainsString("element.crossOrigin = 'anonymous';", $module);
        }

        public function testTheReaderLoadsTheWebAssemblyCoreFromItsOwnPackage(): void
        {
            // tesseract.js's dist/ has no core, so corePath pointing there made every read fail.
            $module = (string) file_get_contents(dirname(__DIR__, 4) . '/assets/ocr.js');

            self::assertMatchesRegularExpression("#corePath: CORE_PATH,#", $module);
            self::assertMatchesRegularExpression("#var CORE_PATH = 'https://cdn\\.jsdelivr\\.net/npm/tesseract\\.js-core@\\d+\\.\\d+\\.\\d+';#", $module);
        }

        public function testTheSummaryNamesTheDefaultLayoutAndItsNumber(): void
        {
            self::assertStringContainsString(
                'data-adct-ocr-summary title="Automatic — works for most posters — Tesseract PSM 3"',
                $this->control()->render('https://adct.org.za/image', 'target')
            );
        }

        private function control(): OcrControl
        {
            return new OcrControl(self::SCRIPT_URL, self::STYLE_URL, self::SETTINGS_SCRIPT_URL);
        }
    }
}
