<?php

declare(strict_types=1);

namespace GitList\Theme;

use PHPUnit\Framework\TestCase;
use Symfony\Component\DomCrawler\Crawler;
use Twig\Environment;
use Twig\Loader\FilesystemLoader;
use Twig\TwigFilter;
use Twig\TwigFunction;

class TablerPageHeaderTest extends TestCase
{
    private const THEME_DIR = __DIR__.'/../../../assets/themes/tabler';

    public function testIsBootingNavOverflowOnRepositoryTabs(): void
    {
        $twig = new Environment(new FilesystemLoader(self::THEME_DIR.'/templates'));
        $twig->addFunction(new TwigFunction('path', fn (string $route, array $parameters = []): string => '/'.$route));
        // page-header.html.twig imports macros.html.twig, whose avatar macro resolves getAvatar() at parse time
        $twig->addFunction(new TwigFunction('getAvatar', fn (?string $email = null, int $size = 60): string => ''));
        $twig->addFilter(new TwigFilter('trans', fn (string $key): string => $key));

        $html = $twig->render('page-header.html.twig', [
            'repository' => ['name' => 'git-bare-repo', 'description' => null],
            'baseRef' => 'master',
            'current' => 'code',
        ]);

        $nav = (new Crawler($html))->filter('nav.nav-overflow');
        $this->assertCount(1, $nav);
        $this->assertSame('nav-overflow', $nav->attr('data-bs-toggle'));
        $this->assertCount(7, $nav->filter('ul.nav > li.nav-item'));
    }

    public function testIsShippingTablerAutoInitForNavOverflowToggle(): void
    {
        $script = (string) file_get_contents(self::THEME_DIR.'/assets/vendor/tabler/js/tabler.esm.min.js');
        $this->assertStringContainsString('[data-bs-toggle="nav-overflow"]', $script);
    }
}
