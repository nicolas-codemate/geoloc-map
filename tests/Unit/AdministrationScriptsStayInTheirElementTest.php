<?php

declare(strict_types=1);

namespace App\Tests\Unit;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * An administration script reaches only its own element: a listener on `document` or `window` is a Stimulus action
 * (`@document`, `@window`), and a lookup in the whole page is a lookup in `this.element`.
 */
class AdministrationScriptsStayInTheirElementTest extends TestCase
{
    private const FORBIDDEN_PATTERNS = [
        'a listener added on document' => '/\bdocument\.addEventListener\(/',
        'a listener added on window' => '/\bwindow\.addEventListener\(/',
        'a document-wide query' => '/\bdocument\.querySelector(?:All)?\(/',
        'a document-wide lookup by id' => '/\bdocument\.getElementById\(/',
    ];

    /**
     * @return iterable<string, array{string}>
     */
    public static function administrationScriptProvider(): iterable
    {
        $scriptsDirectory = dirname(__DIR__, 2) . '/assets/admin';
        $scriptPaths = glob($scriptsDirectory . '/{,*/}*.js', GLOB_BRACE);
        sort($scriptPaths);

        foreach ($scriptPaths as $scriptPath) {
            yield 'assets/admin' . substr($scriptPath, strlen($scriptsDirectory)) => [$scriptPath];
        }
    }

    #[DataProvider('administrationScriptProvider')]
    public function testAnAdministrationScriptNeverReachesTheWholePage(string $scriptPath): void
    {
        $scriptContents = file_get_contents($scriptPath);
        $violations = [];

        foreach (self::FORBIDDEN_PATTERNS as $description => $pattern) {
            if (1 === preg_match($pattern, $scriptContents)) {
                $violations[] = $description;
            }
        }

        $this->assertSame([], $violations, sprintf('%s reaches outside its element.', basename($scriptPath)));
    }
}
