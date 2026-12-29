<?php declare(strict_types=1);

namespace Webwerkwien\ContaoConshoBundle\Tests\Change;

use Webwerkwien\ContaoConshoBundle\Change\ChangeOwner;

/**
 * Finds, in source code, what writes to an order, a product or a stock past
 * Change\TrackedWrites. For the core and the packages beside it: whoever asks
 * the change log never hears of such a write.
 */
final class UntrackedWrites
{
    /**
     * @param string $directory a package's root, with its code in src/
     *
     * @return array<string, list<string>> file => what it writes
     */
    public static function in(string $directory): array
    {
        $found = [];

        foreach (self::sources($directory) as $file => $code) {
            if ([] !== $writes = self::writes($code)) {
                $found[$file] = $writes;
            }
        }

        return $found;
    }

    /**
     * After a tracked insert the connection's lastInsertId() is the log's.
     *
     * @return list<string> the files asking for it nevertheless
     */
    public static function askingTheConnectionForTheId(string $directory): array
    {
        $files = [];

        foreach (self::sources($directory) as $file => $code) {
            if (str_contains($code, 'TrackedWrites') && preg_match('/connection(?:\(\))?->lastInsertId\(/i', $code)) {
                $files[] = $file;
            }
        }

        return $files;
    }

    /**
     * @return list<string>
     */
    public static function writes(string $code): array
    {
        $tables = '(?:'.implode('|', ChangeOwner::tables()).')\b';
        $verb = '(?:UPDATE|(?:INSERT(?:\s+IGNORE)?|REPLACE)\s+INTO|DELETE(?:\s+\w+)?\s+FROM)';

        $plain = '';

        foreach (\PhpToken::tokenize($code) as $token) {
            $plain .= $token->is([\T_COMMENT, \T_DOC_COMMENT]) ? ' ' : $token->text;
        }

        // A tracked statement carries its SQL along. It is fine as long as that
        // writes to the table the call names.
        $plain = (string) preg_replace_callback(
            '/writes->statement(\((?:[^()]++|(?1))*\))/',
            static fn (array $call): string => preg_match('/^\(\s*\'(\w+)\'.*\b'.$verb.'\s+\1\b/is', $call[1]) ? '' : $call[0],
            $plain,
        );

        preg_match_all(
            '/(?:(?<!writes)->(?:insert|update|delete)\(\s*[\'"]'.$tables
            .'|(?:connection|\$db)(?:\(\))?->(?:insert|update|delete)\(\s*[^\'"\s)][^,)]*'
            .'|\b'.$verb.'\s+`?'.$tables
            .'|\b'.$verb.'\s+(?:[\'"]\s*\.|%\d*\$?s|\{?\$)[^,;]{0,30})/i',
            $plain,
            $matches,
        );

        return array_values(array_unique(array_map(static fn (string $write): string => (string) preg_replace('/\s+/', ' ', $write), $matches[0])));
    }

    /**
     * @return array<string, string> file => code
     */
    private static function sources(string $directory): array
    {
        $files = [];

        foreach (new \RecursiveIteratorIterator(new \RecursiveDirectoryIterator($directory.'/src', \FilesystemIterator::SKIP_DOTS)) as $file) {
            if ($file instanceof \SplFileInfo && 'php' === $file->getExtension()) {
                $files[str_replace('\\', '/', substr($file->getPathname(), \strlen($directory) + 1))] = (string) file_get_contents($file->getPathname());
            }
        }

        // A wrong path must not look like clean code.
        return [] !== $files ? $files : throw new \LogicException(\sprintf('No code in "%s/src".', $directory));
    }
}
