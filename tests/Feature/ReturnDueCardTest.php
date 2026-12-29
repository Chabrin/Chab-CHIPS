<?php

namespace Tests\Feature;

use Tests\TestCase;

/**
 * The returns-due card on the four role dashboards is sent collapsed: only its title shows, and the figures stay behind it until
 * someone opens it. That default is in the page as it is sent, not set by the script, so it holds before the script has run.
 */
class ReturnDueCardTest extends TestCase
{
    /**
     * The card arrives closed: the title is a button that says so and points at the panel it opens, and that panel is hidden.
     */
    public function test_the_card_is_sent_collapsed_with_a_title_button_that_opens_its_figures(): void
    {
        $html = view('dashboards.return-due-card')->render();

        $this->assertMatchesRegularExpression('/<button\b[^>]*\bdata-rd="toggle"[^>]*\baria-expanded="false"/', $html);
        $this->assertSame(1, preg_match('/<button\b[^>]*\baria-controls="([^"]+)"/', $html, $controls), 'the button names what it opens');
        $this->assertMatchesRegularExpression('/<div\b[^>]*\bid="' . preg_quote($controls[1], '/') . '"[^>]*\bhidden\b/', $html);
        $this->assertSame(1, substr_count($html, 'aria-expanded='), 'one control opens it');
    }

    /**
     * Everything people look at, the four tiles and the button that leads to the returns, is inside the panel that starts closed.
     */
    public function test_the_tiles_and_the_button_are_inside_the_closed_panel(): void
    {
        $html = view('dashboards.return-due-card')->render();
        $start = strpos($html, 'data-rd="panel"');

        $this->assertNotFalse($start);
        $inside = substr($html, $start);
        $this->assertSame(4, substr_count($inside, 'data-rd="tile"'));
        $this->assertSame(1, substr_count($inside, 'data-rd="link"'));
        $this->assertStringNotContainsString('data-rd="tile"', substr($html, 0, $start));
        $this->assertStringNotContainsString('data-rd="link"', substr($html, 0, $start));
    }

    /**
     * The whole card stays hidden until the server says the person works with returns.
     */
    public function test_the_card_is_hidden_until_the_server_says_the_person_works_with_returns(): void
    {
        $this->assertMatchesRegularExpression('/<section\b[^>]*\bdata-return-due-card\b[^>]*\bhidden\b/', view('dashboards.return-due-card')->render());
    }
}
