<?php

declare(strict_types=1);

namespace Drupal\Tests\aincient_export\Unit;

use Drupal\aincient_export\BasePath;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\TestCase;

/**
 * A sub-path base URL (GitHub Pages project site, atelier-cms#56).
 */
#[Group('aincient_export')]
final class BasePathTest extends TestCase {

  public function testSplitsOriginAndPrefix(): void {
    $b = BasePath::fromBaseUrl('https://diego.github.io/mysite/');
    $this->assertSame('https://diego.github.io', $b->origin);
    $this->assertSame('/mysite', $b->prefix);
    $this->assertFalse(BasePath::fromBaseUrl('https://example.com')->hasPrefix());
    $this->assertFalse(BasePath::fromBaseUrl('https://example.com/')->hasPrefix());
    $this->assertSame('http://localhost:8080', BasePath::fromBaseUrl('http://localhost:8080/a/b')->origin);
    $this->assertSame('/a/b', BasePath::fromBaseUrl('http://localhost:8080/a/b')->prefix);
  }

  public function testNoPrefixLeavesEverythingAlone(): void {
    $b = BasePath::fromBaseUrl('https://example.com');
    $html = '<a href="/about">x</a><img srcset="/a.png 1x, /b.png 2x"><style>a{background:url(/x.png)}</style>';
    $this->assertSame($html, $b->html($html));
    $this->assertSame('a{background:url(/x.png)}', $b->css('a{background:url(/x.png)}'));
  }

  public function testUrls(): void {
    $b = BasePath::fromBaseUrl('https://diego.github.io/mysite');
    $this->assertSame('/mysite/about', $b->url('/about'));
    $this->assertSame('/mysite/', $b->url('/'));
    $this->assertSame('https://diego.github.io/mysite/about?x=1', $b->url('https://diego.github.io/about?x=1'));
    $this->assertSame('https://diego.github.io/mysite/', $b->url('https://diego.github.io'));
    foreach (['//cdn.example.com/x.js', 'https://other.example/a', '#top', 'about', 'data:image/png;base64,AA', 'mailto:a@b.c', 'https://diego.github.iox/a'] as $untouched) {
      $this->assertSame($untouched, $b->url($untouched), $untouched);
    }
  }

  public function testHtml(): void {
    $b = BasePath::fromBaseUrl('https://diego.github.io/mysite');
    $in = <<<'HTML'
<html><head><link rel="stylesheet" href="/css/a.css"><link rel="canonical" href="https://diego.github.io/about">
<meta http-equiv="refresh" content="0; url=/new">
<script src="/js/a.js"></script><script>var p = "/not/touched";</script>
<script type="text/plain" data-consent="analytics" data-src="/modules/x/loader.js"></script>
<script type="application/ld+json">{"url":"https:\/\/diego.github.io\/about","logo":"https://diego.github.io/logo.png"}</script>
<style>.h{background:url("/img/h.png")} @import "/css/b.css";</style></head>
<body><a href='/about'>/about stays text</a><img src="/i.png" srcset="/i-1.png 1x, /i-2.png 2x" style="background:url(/bg.png)">
<a href="https://example.com/x">ext</a><a href="#top">top</a></body></html>
HTML;
    $out = $b->html($in);
    foreach ([
      'href="/mysite/css/a.css"', 'href="https://diego.github.io/mysite/about"', 'url=/mysite/new',
      'src="/mysite/js/a.js"', 'var p = "/not/touched"', 'data-src="/mysite/modules/x/loader.js"',
      '"url":"https:\/\/diego.github.io\/mysite\/about"', '"logo":"https://diego.github.io/mysite/logo.png"',
      'url("/mysite/img/h.png")', '@import "/mysite/css/b.css"', "href='/mysite/about'>/about stays text<",
      'src="/mysite/i.png"', 'srcset="/mysite/i-1.png 1x, /mysite/i-2.png 2x"', 'style="background:url(/mysite/bg.png)"',
      'href="https://example.com/x"', 'href="#top"',
    ] as $expected) {
      $this->assertStringContainsString($expected, $out);
    }
  }

  public function testCssKeepsRelativeAndExternal(): void {
    $b = BasePath::fromBaseUrl('https://diego.github.io/mysite');
    $this->assertSame("url(../fonts/a.woff2) url('/mysite/f.woff') url(https://fonts.example/b.woff)", $b->css("url(../fonts/a.woff2) url('/f.woff') url(https://fonts.example/b.woff)"));
  }

}
