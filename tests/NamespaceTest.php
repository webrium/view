<?php

declare(strict_types=1);

namespace Webrium\View\Tests;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Webrium\View\Engine;
use Webrium\View\ViewException;

/**
 * Named view locations: "shop::product" with an ordered list of folders.
 */
final class NamespaceTest extends TestCase
{
    private string $rootDir;

    protected function setUp(): void
    {
        $this->rootDir = sys_get_temp_dir() . '/webrium_namespace_test_' . bin2hex(random_bytes(6));

        foreach (['views', 'static', 'compiled'] as $dir) {
            mkdir($this->rootDir . '/' . $dir, 0775, true);
        }

        Engine::setViewDir($this->rootDir . '/views');
        Engine::setStaticDir($this->rootDir . '/static');
        Engine::setCompiledDir($this->rootDir . '/compiled');
        Engine::setDefaultHybridCacheTtl(Engine::CACHE_A_WEEK);
        Engine::enableHybridCache(true);

        $this->write('secret.php', 'SECRET');
        $this->write('views/product.php', 'Default folder');
        $this->write('views/layout.php', '<body>@yield(\'content\')</body>');
        $this->write('plugin/product.php', 'Plugin @{{ $name ?? "product" }}');
        $this->write('plugin/cart/items.php', 'Plugin cart');
        $this->write('plugin/page.php', "@section('content')@component('shop::card', ['id' => 7])@endsection");
        $this->write('plugin/card.php', 'Plugin card @{{ $id }}');
        $this->write('plugin/layout.php', '<plugin>@yield(\'content\')</plugin>');
        $this->write('parent/product.php', 'Parent product');
        $this->write('theme/product.php', 'Theme product');
        $this->write('theme/card.php', 'Theme card @{{ $id }}');
    }

    protected function tearDown(): void
    {
        // Namespaces are static state, so they must not reach other tests.
        foreach (['shop', 'blog'] as $namespace) {
            Engine::setNamespace($namespace, []);
        }
        $this->remove($this->rootDir);
    }

    public function testFirstFolderThatContainsTheViewWins(): void
    {
        Engine::setNamespace('shop', $this->dirs('theme', 'parent', 'plugin'));
        self::assertSame('Theme product', Engine::render('shop::product'));

        Engine::setNamespace('shop', $this->dirs('parent', 'theme', 'plugin'));
        self::assertSame('Parent product', Engine::render('shop::product'));
    }

    public function testLookupFallsBackToALaterFolder(): void
    {
        Engine::setNamespace('shop', $this->dirs('missing', 'theme', 'plugin'));

        self::assertSame('Plugin cart', Engine::render('shop::cart/items'));
        self::assertSame('Plugin cart', Engine::render('shop::cart/items.php'));
    }

    public function testASingleFolderCanBeGivenAsAString(): void
    {
        Engine::setNamespace('shop', $this->rootDir . '/plugin/');

        self::assertSame('Plugin Lamp', Engine::render('shop::product', ['name' => 'Lamp']));
    }

    public function testNamesWithoutANamespaceUseTheDefaultFolder(): void
    {
        Engine::setNamespace('shop', $this->dirs('theme'));

        self::assertSame('Default folder', Engine::render('product'));
    }

    public function testNamespacesAreIndependent(): void
    {
        Engine::setNamespace('shop', $this->dirs('theme'));
        Engine::setNamespace('blog', $this->dirs('parent'));

        self::assertSame('Theme product', Engine::render('shop::product'));
        self::assertSame('Parent product', Engine::render('blog::product'));
    }

    public function testLayoutsAndComponentsUseTheSameLookup(): void
    {
        Engine::setNamespace('shop', $this->dirs('theme', 'plugin'));

        self::assertSame('<body>Theme card 7</body>', Engine::renderLayout('layout', 'shop::page'));
        self::assertSame('<plugin>Theme card 7</plugin>', Engine::renderLayout('shop::layout', 'shop::page'));
        self::assertSame('Theme card 3', Engine::component('shop::card', ['id' => 3]));
    }

    public function testUnknownNamespaceIsReported(): void
    {
        $this->expectException(ViewException::class);
        $this->expectExceptionMessage("View namespace 'shop' is not registered");

        Engine::render('shop::product');
    }

    public function testEmptyListRemovesANamespace(): void
    {
        Engine::setNamespace('shop', $this->dirs('theme'));
        Engine::setNamespace('shop', []);

        $this->expectExceptionMessage("View namespace 'shop' is not registered");
        Engine::render('shop::product');
    }

    public function testMissingViewListsTheSearchedFolders(): void
    {
        Engine::setNamespace('shop', $this->dirs('theme', 'plugin'));

        $this->expectException(ViewException::class);
        $this->expectExceptionMessage(implode(', ', $this->dirs('theme', 'plugin')));

        Engine::render('shop::nothing');
    }

    #[DataProvider('unsafeNames')]
    public function testNamespacedNamesCannotLeaveTheirFolder(string $name): void
    {
        Engine::setNamespace('shop', $this->dirs('theme', 'plugin'));

        $this->expectException(ViewException::class);
        $this->expectExceptionMessage('path traversal not allowed');

        Engine::render($name);
    }

    /** @return array<string,array{string}> */
    public static function unsafeNames(): array
    {
        return [
            'parent'        => ['shop::../secret'],
            'leading slash' => ['shop::/../secret'],
            'nested'        => ['shop::cart/../../secret'],
            'backslash'     => ['shop::..\\secret'],
        ];
    }

    #[DataProvider('invalidNamespaces')]
    public function testInvalidNamespaceNamesAreRefused(string $namespace): void
    {
        $this->expectException(ViewException::class);
        $this->expectExceptionMessage('Invalid view namespace');

        Engine::setNamespace($namespace, $this->dirs('theme'));
    }

    /** @return array<string,array{string}> */
    public static function invalidNamespaces(): array
    {
        return ['empty' => [''], 'slash' => ['a/b'], 'dots' => ['..'], 'colon' => ['a::b'], 'newline' => ["shop\n"]];
    }

    public function testEmptyFolderIsRefused(): void
    {
        $this->expectException(ViewException::class);

        Engine::setNamespace('shop', [$this->rootDir . '/theme', '']);
    }

    public function testHybridCacheDoesNotMixThemes(): void
    {
        $data = fn (): array => [];

        Engine::setNamespace('shop', $this->dirs('theme', 'plugin'));
        self::assertStringContainsString('Theme product', (string) Engine::hybrid('shop::product', 'k', $data));

        Engine::setNamespace('shop', $this->dirs('parent', 'plugin'));
        self::assertFalse(Engine::hybrid('shop::product', 'k'));
        self::assertStringContainsString('Parent product', (string) Engine::hybrid('shop::product', 'k', $data));

        Engine::setNamespace('shop', $this->dirs('theme', 'plugin'));
        self::assertStringContainsString('Theme product', (string) Engine::hybrid('shop::product', 'k'));
    }

    public function testHybridCacheSeesNamespacedComponentsInsideAPlainView(): void
    {
        $this->write('views/home.php', "@component('shop::product')");
        $data = fn (): array => [];

        Engine::setNamespace('shop', $this->dirs('theme'));
        self::assertStringContainsString('Theme product', (string) Engine::hybrid('home', 'k', $data));

        Engine::setNamespace('shop', $this->dirs('parent'));
        self::assertStringContainsString('Parent product', (string) Engine::hybrid('home', 'k', $data));
    }

    public function testHybridCacheIgnoresTheRegistrationOrderOfNamespaces(): void
    {
        Engine::setNamespace('shop', $this->dirs('theme'));
        Engine::setNamespace('blog', $this->dirs('parent'));
        Engine::hybrid('product', 'k', fn (): array => []);

        Engine::setNamespace('shop', []);
        Engine::setNamespace('shop', $this->dirs('theme'));

        self::assertNotFalse(Engine::hybrid('product', 'k'));
    }

    /** @return string[] */
    private function dirs(string ...$names): array
    {
        return array_map(fn (string $name): string => $this->rootDir . '/' . $name, $names);
    }

    private function write(string $path, string $content): void
    {
        $file = $this->rootDir . '/' . $path;
        if (!is_dir(dirname($file))) {
            mkdir(dirname($file), 0775, true);
        }
        file_put_contents($file, $content);
    }

    private function remove(string $path): void
    {
        if (is_file($path)) {
            unlink($path);
            return;
        }

        foreach (array_diff(scandir($path) ?: [], ['.', '..']) as $item) {
            $this->remove($path . '/' . $item);
        }
        rmdir($path);
    }
}
