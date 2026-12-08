<?php

declare(strict_types=1);

namespace Tests\Unit\Invoices\Domain;

use PhpToken;
use PHPUnit\Framework\TestCase;
use RecursiveDirectoryIterator;
use RecursiveIteratorIterator;
use ReflectionFunction;
use SplFileInfo;

/**
 * Deptrac keeps vendor classes out of the Domain; it does not see calls to global functions. This
 * test covers them: every function the Domain calls must be PHP's own, so a Laravel helper such as
 * now() or config() fails it without a list of helpers to maintain.
 */
final class DomainCallsOnlyPhpFunctionsTest extends TestCase
{
    private const string DOMAIN = __DIR__.'/../../../../src/Modules/Invoices/Domain';

    public function testDomainCallsOnlyPhpsOwnFunctions(): void
    {
        $calls = [];

        foreach (new RecursiveIteratorIterator(new RecursiveDirectoryIterator(self::DOMAIN)) as $file) {
            if ($file instanceof SplFileInfo && $file->getExtension() === 'php') {
                foreach ($this->functionCalls((string) file_get_contents($file->getPathname())) as $function) {
                    $calls[$function] = $file->getFilename();
                }
            }
        }

        self::assertNotEmpty($calls, 'The scan found no function calls at all.');
        foreach ($calls as $function => $file) {
            self::assertTrue(new ReflectionFunction($function)->isInternal(), "{$file} calls {$function}(), which is not part of PHP.");
        }
    }

    /** @return list<string> Global functions called in the code, without duplicates. */
    private function functionCalls(string $code): array
    {
        $tokens = array_values(array_filter(
            PhpToken::tokenize($code),
            static fn (PhpToken $token): bool => ! $token->isIgnorable(),
        ));
        $skipBefore = [T_OBJECT_OPERATOR, T_NULLSAFE_OBJECT_OPERATOR, T_DOUBLE_COLON, T_FUNCTION, T_NEW, T_ATTRIBUTE];
        $functions = [];

        foreach ($tokens as $i => $token) {
            $isName = $token->is([T_STRING, T_NAME_FULLY_QUALIFIED]);
            $isCall = isset($tokens[$i + 1]) && $tokens[$i + 1]->text === '(';
            $previous = $tokens[$i - 1] ?? null;

            if ($isName && $isCall && ($previous === null || ! $previous->is($skipBefore))) {
                $name = ltrim($token->text, '\\');
                if (function_exists($name)) {
                    $functions[$name] = true;
                }
            }
        }

        return array_keys($functions);
    }
}
