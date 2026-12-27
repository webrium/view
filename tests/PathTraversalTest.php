<?php

declare(strict_types=1);

namespace Webrium\View\Tests;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Webrium\View\Engine;
use Webrium\View\ViewException;

/**
 * A view or static file name must never reach a file outside its base folder.
 */
final class PathTraversalTest extends TestCase
{
    private string $rootDir;

    protected function setUp(): void
    {
        $this->rootDir = sys_get_temp_dir() . '/webrium_traversal_test_' . bin2hex(random_bytes(6));

        foreach (['views/pages', 'views/v1..v2', 'views-private', 'static/css', 'static-private', 'compiled'] as $dir) {
            mkdir($this->rootDir . '/' . $dir, 0775, true);
        }

        Engine::setViewDir($this->rootDir . '/views');
        Engine::setStaticDir($this->rootDir . '/static');
        Engine::setCompiledDir($this->rootDir . '/compiled');

        $this->write('secret.php', 'SECRET');
        $this->write('views-private/secret.php', 'SECRET');
        $this->write('static-private/secret.txt', 'SECRET');
        $this->write('views/home.php', 'Home');
        $this->write('views/layout.php', '<main>@yield(\'content\')</main>');
        $this->write('views/component.php', '@component($name)');
        $this->write('views/pages/about.php', 'About');
        $this->write('views/v1..v2/notes.php', 'Notes');
        $this->write('static/css/site.css', 'body{}');
    }

    protected function tearDown(): void
    {
        $this->remove($this->rootDir);
    }

    /** @return array<string,array{string}> */
    public static function unsafeViewNames(): array
    {
        return [
            'parent'                    => ['../secret'],
            'parent with extension'     => ['../secret.php'],
            'leading slash'             => ['/../secret'],
            'nested'                    => ['pages/../../secret'],
            'sibling with same prefix'  => ['../views-private/secret'],
            'backslashes'               => ['..\\secret'],
            'mixed separators'          => ['pages\\../..\\secret'],
            'padded with spaces'        => ['.. /secret'],
            'stays inside the folder'   => ['pages/../home'],
        ];
    }

    #[DataProvider('unsafeViewNames')]
    public function testRenderRefusesParentSegments(string $name): void
    {
        $this->assertRefused(fn () => Engine::render($name));
    }

    #[DataProvider('unsafeViewNames')]
    public function testLayoutRefusesParentSegments(string $name): void
    {
        $this->assertRefused(fn () => Engine::renderLayout($name, 'home'));
        $this->assertRefused(fn () => Engine::renderLayout('layout', $name));
        $this->assertRefused(fn () => Engine::renderLayoutWithSections($name, ['content' => 'x']));
    }

    #[DataProvider('unsafeViewNames')]
    public function testComponentRefusesParentSegments(string $name): void
    {
        $this->assertRefused(fn () => Engine::component($name));
        $this->assertRefused(fn () => Engine::render('component', ['name' => $name]));
    }

    #[DataProvider('unsafeViewNames')]
    public function testHybridMethodsRefuseParentSegments(string $name): void
    {
        $data = fn (): array => [];

        $this->assertRefused(fn () => Engine::hybrid($name, 'key', $data));
        $this->assertRefused(fn () => Engine::hybridLayout($name, 'home', 'key', $data));
        $this->assertRefused(fn () => Engine::hybridLayout('layout', $name, 'key', $data));
        $this->assertRefused(fn () => Engine::hybridSection($name, 'content', 'key', $data));
        $this->assertRefused(fn () => Engine::hybridComponent($name, 'key', $data));
    }

    public function testDotsInsideANameAreStillAllowed(): void
    {
        self::assertSame('Notes', Engine::render('v1..v2/notes'));
        self::assertSame('About', Engine::render('./pages/about'));
    }

    public function testSymbolicLinksInTheViewFolderKeepWorking(): void
    {
        if (!@symlink($this->rootDir . '/views-private', $this->rootDir . '/views/linked')) {
            self::markTestSkipped('Symbolic links are not available.');
        }

        self::assertSame('SECRET', Engine::render('linked/secret'));
    }

    public function testStaticFileInsideTheFolderIsReturned(): void
    {
        self::assertSame('body{}', Engine::staticFile('css/site.css'));
        self::assertSame('body{}', Engine::staticFile('css/../css/site.css'));
    }

    public function testStaticFileRefusesFilesOutsideTheFolder(): void
    {
        $this->assertRefused(fn () => Engine::staticFile('../secret.php'));
    }

    public function testStaticFileRefusesASiblingFolderWithTheSamePrefix(): void
    {
        $this->assertRefused(fn () => Engine::staticFile('../static-private/secret.txt'));
    }

    private function assertRefused(callable $callback): void
    {
        try {
            $output = $callback();
        } catch (ViewException $exception) {
            self::assertStringContainsString('path traversal not allowed', $exception->getMessage());
            return;
        }

        self::fail('The path was accepted and returned: ' . var_export($output, true));
    }

    private function write(string $path, string $content): void
    {
        file_put_contents($this->rootDir . '/' . $path, $content);
    }

    private function remove(string $path): void
    {
        if (is_link($path) || is_file($path)) {
            unlink($path);
            return;
        }

        foreach (array_diff(scandir($path) ?: [], ['.', '..']) as $item) {
            $this->remove($path . '/' . $item);
        }
        rmdir($path);
    }
}
