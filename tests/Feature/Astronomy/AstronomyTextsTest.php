<?php

declare(strict_types=1);

namespace Tests\Feature\Astronomy;

use App\Services\Astronomy\SunMoonService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class AstronomyTextsTest extends TestCase
{
    use RefreshDatabase;

    /** The dashboard showed keys such as "New Moon hint" instead of the explanation. */
    public function test_the_dashboard_has_the_text_of_every_event_explanation(): void
    {
        $html = (string) $this->get('/en-us')->assertOk()->getContent();
        $texts = $this->dashboardTexts($html);

        foreach ($this->hintKeys() as $key) {
            $this->assertArrayHasKey($key, $texts);
            $this->assertNotSame($key, $texts[$key], "{$key} has no translation");
        }
    }

    public function test_every_upcoming_event_uses_a_known_explanation(): void
    {
        $hints = array_filter(array_column(app(SunMoonService::class)->getUpcomingEvents(1500), 'hint'));

        $this->assertNotEmpty($hints);
        $this->assertSame([], array_values(array_diff($hints, $this->hintKeys())));
    }

    /** The note under the ISS passes was Dutch in every language. */
    public function test_the_note_about_estimated_passes_follows_the_language(): void
    {
        $english = 'Estimated times. Check spotthestation.nasa.gov for exact times.';
        $dutch = 'Geschatte tijden. Kijk op spotthestation.nasa.gov voor de exacte tijden.';

        $this->get('/en-us/astronomy')->assertOk()->assertSee($english)->assertDontSee('Geschatte tijden');
        $this->get('/nl-nl/astronomy')->assertOk()->assertSee($dutch)->assertDontSee($english);
    }

    /**
     * Browsers do not treat a <template> inside an <svg> as a template, so
     * Alpine cannot loop over it and logs errors instead.
     */
    public function test_no_view_has_a_template_inside_an_svg(): void
    {
        $found = [];
        $files = new \RecursiveIteratorIterator(new \RecursiveDirectoryIterator(resource_path('views'), \FilesystemIterator::SKIP_DOTS));

        foreach ($files as $file) {
            preg_match_all('/<svg\b.*?<\/svg>/s', (string) file_get_contents($file->getPathname()), $svgs);
            foreach ($svgs[0] as $svg) {
                if (str_contains($svg, '<template')) {
                    $found[] = $file->getFilename();
                }
            }
        }

        $this->assertSame([], $found);
    }

    /** @return list<string> */
    private function hintKeys(): array
    {
        return SunMoonService::eventHintKeys();
    }

    /** @return array<string, string> */
    private function dashboardTexts(string $html): array
    {
        $this->assertSame(1, preg_match('/__METEO_DASHBOARD_CONFIG__ = (\{.*\});/', $html, $match));

        return json_decode($match[1], true, flags: JSON_THROW_ON_ERROR)['i18n'];
    }
}
