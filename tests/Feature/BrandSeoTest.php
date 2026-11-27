<?php

declare(strict_types=1);

namespace Tests\Feature;

use Tests\TestCase;

/** P2-5: публичный бренд, индексация и отделение от чужих брендов. */
final class BrandSeoTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();

        config()->set('brand.name', 'BM Systems');
        config()->set('brand.domain', 'https://corpms.example');
        config()->set('brand.slogan', 'Рабочее пространство компании, где Bumi объясняет ваши данные');
        config()->set('brand.legal_owner', 'ООО «Пример»');
        config()->set('brand.copyright_year', '2026');
    }

    public function test_landing_has_unique_brand_metadata_seo_and_visible_bumi(): void
    {
        $html = $this->get('/')->assertOk()->getContent();

        self::assertStringContainsString('<title>BM Systems — рабочее пространство компании</title>', $html);
        self::assertStringContainsString('<meta name="robots" content="index,follow">', $html);
        self::assertStringContainsString('<link rel="canonical" href="https://corpms.example/">', $html);
        self::assertStringContainsString('<meta property="og:site_name" content="BM Systems">', $html);
        self::assertStringContainsString('application/ld+json', $html);
        self::assertStringContainsString('© 2026 ООО «Пример»', $html);
        self::assertStringContainsString('Bumi', $html);

        self::assertSame(0, preg_match('/BM System(?!s)/', $html));
        self::assertStringNotContainsString('b+m', $html);
        self::assertStringNotContainsString('bumi.ai', $html);
        self::assertStringNotContainsString('Бими', $html);
    }

    public function test_private_pages_are_noindex_and_legal_pages_are_indexable(): void
    {
        $login = $this->get('/login')->assertOk()->getContent();
        self::assertStringContainsString('<meta name="robots" content="noindex,nofollow">', $login);

        foreach (['/privacy', '/terms', '/cookies'] as $path) {
            $html = $this->get($path)->assertOk()->getContent();
            self::assertStringContainsString('<meta name="robots" content="index,follow">', $html, $path);
            self::assertStringContainsString('© 2026 ООО «Пример»', $html, $path);
        }
    }

    public function test_sitemap_uses_brand_domain_only_for_public_pages(): void
    {
        $xml = $this->get('/sitemap.xml')
            ->assertOk()
            ->assertHeader('Content-Type', 'application/xml')
            ->getContent();

        foreach (['/', '/privacy', '/terms', '/cookies'] as $path) {
            self::assertStringContainsString('<loc>https://corpms.example'.$path.'</loc>', $xml);
        }
        self::assertStringContainsString('<changefreq>daily</changefreq>', $xml);
        self::assertStringContainsString('<lastmod>', $xml);
        self::assertStringNotContainsString('/dashboard', $xml);
    }

    public function test_robots_disallows_private_routes_and_points_to_sitemap(): void
    {
        $robots = (string) file_get_contents(public_path('robots.txt'));

        self::assertStringContainsString('Disallow: /login', $robots);
        self::assertStringContainsString('Disallow: /dashboard', $robots);
        self::assertStringContainsString('Disallow: /audit', $robots);
        self::assertStringContainsString('Disallow: /api/', $robots);
        self::assertStringContainsString('Sitemap: /sitemap.xml', $robots);
    }
}
