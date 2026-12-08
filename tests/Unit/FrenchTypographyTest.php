<?php

declare(strict_types=1);

namespace App\Tests\Unit;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Twig\Environment;
use Twig\Loader\ArrayLoader;
use Twig\Source;
use Twig\Token;

/**
 * French interface texts put a narrow no-break space (U+202F) before ":", ";", "?" and "!", inside "«" and "»",
 * and use the single character "…" instead of three dots.
 */
class FrenchTypographyTest extends TestCase
{
    private const FORBIDDEN_TYPOGRAPHY_PATTERNS = [
        'a regular or no-break space before ":", ";", "?" or "!"' => '/(?<![=<>(,])[ \x{00A0}][:;?!](?=\s|$)/u',
        'a regular or no-break space after "«"' => '/«[ \x{00A0}]/u',
        'a regular or no-break space before "»"' => '/[ \x{00A0}]»/u',
        'three dots instead of "…"' => '/\.\.\./u',
    ];

    /**
     * @return iterable<string, array{string}>
     */
    public static function interfaceSourceFileProvider(): iterable
    {
        yield from self::filesMatching('/templates', 'twig');
        yield from self::filesMatching('/src', 'php');
        yield from self::filesMatching('/assets/admin', 'js');
    }

    #[DataProvider('interfaceSourceFileProvider')]
    public function testAnInterfaceSourceFileWritesFrenchTypography(string $filePath): void
    {
        $fileContents = $this->readFile($filePath);

        $violations = match (pathinfo($filePath, PATHINFO_EXTENSION)) {
            'twig' => $this->findViolationsInTwigTemplate($fileContents),
            'php' => $this->findViolationsInPhpStrings($fileContents),
            'js' => $this->findViolationsInJavascriptStrings($fileContents),
        };

        $this->assertSame([], $violations, $this->describeViolations($filePath, $violations));
    }

    /**
     * @return iterable<string, array{string, bool}>
     */
    public static function textProvider(): iterable
    {
        yield 'regular space before a colon' => ['Dernier envoi : jamais', true];
        yield 'narrow no-break space before a colon' => ["Dernier envoi\u{202F}: jamais", false];
        yield 'no-break space before a colon' => ["Dernier envoi\u{00A0}: jamais", true];
        yield 'regular space before a semicolon' => ['Un ; deux', true];
        yield 'regular space before a question mark' => ['Supprimer cette carte ?', true];
        yield 'narrow no-break space before a question mark' => ["Supprimer cette carte\u{202F}?", false];
        yield 'regular space before an exclamation mark' => ['Attention !', true];
        yield 'regular space after an opening guillemet' => ['Carte « Accueil »', true];
        yield 'narrow no-break spaces inside guillemets' => ["Carte «\u{202F}Accueil\u{202F}»", false];
        yield 'three dots' => ['Chargement en cours...', true];
        yield 'ellipsis character' => ['Chargement en cours…', false];
        yield 'colon followed by text, as in a query parameter' => ['WHERE id = :id AND name = ?1', false];
        yield 'question mark placeholder of an SQL statement' => ['UPDATE map SET name = ? WHERE id = ?', false];
        yield 'colon without a space before it' => ['Dernier envoi: jamais', false];
    }

    #[DataProvider('textProvider')]
    public function testThePatternsFlagOnlyTheForbiddenSpacing(string $text, bool $expectedToBeFlagged): void
    {
        $this->assertSame($expectedToBeFlagged, [] !== $this->findViolationsInText($text, 1));
    }

    public function testATwigTemplateChecksTheStringLiteralsOfItsExpressionsAndStatements(): void
    {
        $template = <<<'TWIG'
            {% set pageTitle = 'Nouvel objet de la carte « ' ~ mapName ~ ' »' %}
            <p>{{ ready ? 'Prêt ?' : "Pas prêt" }}</p>
            TWIG;

        $violations = $this->findViolationsInTwigTemplate($template);

        $this->assertCount(3, $violations);
        $this->assertStringStartsWith('line 1: ', $violations[0]);
        $this->assertStringStartsWith('line 1: ', $violations[1]);
        $this->assertStringStartsWith('line 2: ', $violations[2]);
    }

    public function testATwigTemplateIgnoresExpressionsStatementsCommentsStylesScriptsAndCode(): void
    {
        $template = <<<'TWIG'
            <style>.panel { top: 0; }</style>
            <script>const label = ready ? 'a' : 'b';</script>
            {# Reste : ignoré ? #}
            {% set label = count > 1 ? 'règles' : 'règle' %}
            <p>{{ count > 1 ? 'règles horaires' : 'règle horaire' }}</p>
            <p>Voir <code>a : b</code> sur https://example.org/</p>
            <a href="/x?y=1" class="a : b">Lien</a>
            TWIG;

        $this->assertSame([], $this->findViolationsInTwigTemplate($template));
    }

    public function testATwigTemplateReportsTheLineOfTheTextAroundAnExpression(): void
    {
        $template = "<p>Première ligne</p>\n<p>Valeur : {{ value }}</p>\n";

        $violations = $this->findViolationsInTwigTemplate($template);

        $this->assertCount(1, $violations);
        $this->assertStringStartsWith('line 2: ', $violations[0]);
    }

    public function testAPhpFileOnlyChecksStringLiterals(): void
    {
        $phpCode = <<<'PHP'
            <?php
            // Comment : not scanned ?
            $isReady = $ready ? 'oui' : 'non';
            $message = 'Dernier envoi : jamais';
            $interpolated = "Valeur : {$value}";
            PHP;

        $violations = $this->findViolationsInPhpStrings($phpCode);

        $this->assertCount(2, $violations);
        $this->assertStringStartsWith('line 4: ', $violations[0]);
        $this->assertStringStartsWith('line 5: ', $violations[1]);
    }

    public function testAJavascriptFileOnlyChecksStringLiterals(): void
    {
        $javascriptCode = <<<'JS'
            // Comment : not scanned ?
            const isReady = ready ? 'oui' : 'non';
            /* Block comment : not scanned */
            element.textContent = 'Sélectionné : copiez';
            element.title = `Valeur : ${value}`;
            JS;

        $violations = $this->findViolationsInJavascriptStrings($javascriptCode);

        $this->assertCount(2, $violations);
        $this->assertStringStartsWith('line 4: ', $violations[0]);
        $this->assertStringStartsWith('line 5: ', $violations[1]);
    }

    /**
     * @return iterable<string, array{string}>
     */
    private static function filesMatching(string $directoryUnderProjectRoot, string $extension): iterable
    {
        $projectRoot = \dirname(__DIR__, 2);
        $iterator = new \RecursiveIteratorIterator(new \RecursiveDirectoryIterator(
            $projectRoot.$directoryUnderProjectRoot,
            \FilesystemIterator::SKIP_DOTS,
        ));

        $relativePaths = [];
        foreach ($iterator as $fileInfo) {
            \assert($fileInfo instanceof \SplFileInfo);
            if ($fileInfo->isFile() && $extension === $fileInfo->getExtension()) {
                $relativePaths[] = substr($fileInfo->getPathname(), \strlen($projectRoot) + 1);
            }
        }
        sort($relativePaths);

        foreach ($relativePaths as $relativePath) {
            yield $relativePath => [$relativePath];
        }
    }

    private function readFile(string $relativePath): string
    {
        $contents = file_get_contents(\dirname(__DIR__, 2).'/'.$relativePath);
        $this->assertIsString($contents);

        return $contents;
    }

    /**
     * @param list<string> $violations
     */
    private function describeViolations(string $relativePath, array $violations): string
    {
        return $relativePath."\n".implode("\n", $violations);
    }

    /**
     * @return list<string>
     */
    private function findViolationsInTwigTemplate(string $template): array
    {
        $twigEnvironment = new Environment(new ArrayLoader());
        $tokenStream = $twigEnvironment->tokenize(new Source($template, 'template'));

        $textOutsideTwigCode = '';
        $stringLiteralViolations = [];
        while (!$tokenStream->isEOF()) {
            $token = $tokenStream->getCurrent();
            if ($token->test(Token::TEXT_TYPE)) {
                $textOutsideTwigCode = $this->appendAtLine($textOutsideTwigCode, $token->getValue(), $token->getLine());
            }
            if ($token->test(Token::STRING_TYPE)) {
                array_push($stringLiteralViolations, ...$this->findViolationsInText($token->getValue(), $token->getLine()));
            }
            $tokenStream->next();
        }

        $visibleText = $textOutsideTwigCode;
        $patternsOfInvisibleParts = [
            '/<style\b.*?<\/style>/is',
            '/<script\b.*?<\/script>/is',
            '/<code\b.*?<\/code>/is',
            '/<[^>]*>/s',
        ];
        foreach ($patternsOfInvisibleParts as $patternOfInvisiblePart) {
            $visibleText = $this->removeKeepingLineBreaks($patternOfInvisiblePart, $visibleText);
        }

        $violations = $this->findViolationsInText($visibleText, 1);
        array_push($violations, ...$stringLiteralViolations);
        sort($violations, SORT_NATURAL);

        return $violations;
    }

    /**
     * Twig code between two texts is dropped, so that an HTML tag cut by an expression, as in <a href="{{ url }}">, is still one tag.
     */
    private function appendAtLine(string $text, string $appendedText, int $lineOfAppendedText): string
    {
        $lineAtEndOfText = 1 + substr_count($text, "\n");
        $missingLineBreaks = max(0, $lineOfAppendedText - $lineAtEndOfText);

        return $text.str_repeat("\n", $missingLineBreaks).$appendedText;
    }

    private function removeKeepingLineBreaks(string $pattern, string $text): string
    {
        $replaced = preg_replace_callback(
            $pattern,
            static fn (array $match): string => str_repeat("\n", substr_count($match[0], "\n")),
            $text,
        );
        \assert(\is_string($replaced));

        return $replaced;
    }

    /**
     * @return list<string>
     */
    private function findViolationsInPhpStrings(string $phpCode): array
    {
        $violations = [];
        foreach (token_get_all($phpCode) as $token) {
            if (!\is_array($token)) {
                continue;
            }
            if (!\in_array($token[0], [T_CONSTANT_ENCAPSED_STRING, T_ENCAPSED_AND_WHITESPACE], true)) {
                continue;
            }
            $text = T_CONSTANT_ENCAPSED_STRING === $token[0] ? substr($token[1], 1, -1) : $token[1];
            array_push($violations, ...$this->findViolationsInText($text, $token[2]));
        }

        return $violations;
    }

    /**
     * @return list<string>
     */
    private function findViolationsInJavascriptStrings(string $javascriptCode): array
    {
        $commentsAndStringsPattern = '/\/\/[^\n]*|\/\*.*?\*\/|\'(?:[^\'\\\\\n]|\\\\.)*\'|"(?:[^"\\\\\n]|\\\\.)*"|`(?:[^`\\\\]|\\\\.)*`/s';
        preg_match_all($commentsAndStringsPattern, $javascriptCode, $matches, PREG_OFFSET_CAPTURE);

        $violations = [];
        foreach ($matches[0] as [$matchedText, $byteOffset]) {
            if (str_starts_with($matchedText, '//') || str_starts_with($matchedText, '/*')) {
                continue;
            }
            $firstLine = 1 + substr_count($javascriptCode, "\n", 0, $byteOffset);
            array_push($violations, ...$this->findViolationsInText(substr($matchedText, 1, -1), $firstLine));
        }

        return $violations;
    }

    /**
     * @return list<string>
     */
    private function findViolationsInText(string $text, int $firstLine): array
    {
        $violations = [];
        foreach (self::FORBIDDEN_TYPOGRAPHY_PATTERNS as $problem => $pattern) {
            preg_match_all($pattern, $text, $matches, PREG_OFFSET_CAPTURE);
            foreach ($matches[0] as [, $byteOffset]) {
                $lineNumber = $firstLine + substr_count($text, "\n", 0, $byteOffset);
                $violations[] = \sprintf('line %d: %s in "%s"', $lineNumber, $problem, $this->extractLineAround($text, $byteOffset));
            }
        }
        sort($violations, SORT_NATURAL);

        return $violations;
    }

    private function extractLineAround(string $text, int $byteOffset): string
    {
        $lineStart = strrpos(substr($text, 0, $byteOffset), "\n");
        $lineStart = false === $lineStart ? 0 : $lineStart + 1;
        $lineEnd = strpos($text, "\n", $byteOffset);
        $lineEnd = false === $lineEnd ? \strlen($text) : $lineEnd;

        return trim(substr($text, $lineStart, $lineEnd - $lineStart));
    }
}
