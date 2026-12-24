<?php

namespace Tests\Feature\Http;

use Illuminate\Foundation\Testing\RefreshDatabase;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

/** Tamu langsung melihat halaman login dalam bahasa browsernya (T-AUTH-9). */
class GuestLanguageTest extends TestCase {
    use RefreshDatabase;

    protected function setUp(): void {
        parent::setUp();
        $this->withoutVite();
    }

    /** @return array<string, array{0: ?string, 1: string}> */
    public static function browsers(): array {
        return [
            'Indonesia'           => ['id-ID,id;q=0.9,en;q=0.8', 'id'],
            'Inggris'             => ['en-US,en;q=0.9', 'en'],
            'bahasa tak tersedia' => ['fr-FR,fr;q=0.9', 'en'],
        ];
    }

    #[DataProvider('browsers')]
    public function test_guest_sees_login_in_the_browser_language(string $accept, string $expected): void {
        $this->get(route('login'), ['Accept-Language' => $accept])
            ->assertOk()
            ->assertCookie('lang', $expected)
            ->assertInertia(fn ($page) => $page->component('Auth/Login')->where('lang', $expected));
    }

    public function test_the_chosen_language_wins_over_the_browser_and_an_unknown_cookie_is_ignored(): void {
        $this->withCookie('lang', 'en')->get(route('login'), ['Accept-Language' => 'id'])->assertInertia(fn ($page) => $page->where('lang', 'en'));
        $this->withCookie('lang', '../xx')->get(route('login'), ['Accept-Language' => 'id'])->assertCookie('lang', 'id');
    }

    public function test_number_separators_follow_the_language_on_the_same_session(): void {
        foreach (['id' => '#.###,##', 'en' => '#,###.##'] as $locale => $pattern) {
            $this->withCookie('lang', $locale)->get(route('login'))->assertInertia(fn ($page) => $page->where('preferences.default_number_format', $pattern));
        }
    }

    public function test_only_available_languages_can_be_chosen(): void {
        $this->post(route('lang.set'), ['code' => 'id'])->assertCookie('lang', 'id');
        $this->post(route('lang.set'), ['code' => 'xx'])->assertSessionHasErrors('code');
    }
}
