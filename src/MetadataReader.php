<?php

declare(strict_types=1);

namespace Atatusoft\CliBootstrap;

/** Reads Composer's generated array metadata without executing its PHP. */
final class MetadataReader
{
    private const int MAXIMUM_BYTES = 8_388_608;
    private const int MAXIMUM_TOKENS = 1_000_000;
    /** @var list<\PhpToken> */
    private array $tokens;
    private int $position = 0;
    /** @var array<string, string> */
    private array $variables = [];

    private function __construct(private readonly string $directory, string $source)
    {
        $this->tokens = array_values(array_filter(\PhpToken::tokenize($source),
            static fn (\PhpToken $token): bool => !in_array($token->id, [T_WHITESPACE, T_COMMENT, T_DOC_COMMENT], true)));
        if (count($this->tokens) > self::MAXIMUM_TOKENS) {
            throw new \RuntimeException('Composer metadata exceeds its token limit.');
        }
    }

    /** @return array<array-key, mixed> */
    public static function read(string $path): array
    {
        if (!is_file($path) || !is_readable($path)) {
            throw new \RuntimeException('Composer metadata is missing or unreadable: ' . $path);
        }
        $source = file_get_contents($path, length: self::MAXIMUM_BYTES + 1);
        if ($source === false || strlen($source) > self::MAXIMUM_BYTES) {
            throw new \RuntimeException('Composer metadata exceeds its byte limit.');
        }
        return (new self(dirname($path), $source))->parse();
    }

    /** @return array<array-key, mixed> */
    private function parse(): array
    {
        $this->expect(T_OPEN_TAG);
        while ($this->peek()?->id === T_VARIABLE) {
            $name = $this->take()->text;
            if (!in_array($name, ['$vendorDir', '$baseDir'], true) || isset($this->variables[$name])) {
                throw new \RuntimeException('Unexpected Composer metadata variable.');
            }
            $this->expect('=');
            $value = $this->expression();
            if (!is_string($value)) {
                throw new \RuntimeException('Composer metadata paths must be strings.');
            }
            $this->variables[$name] = $value;
            $this->expect(';');
        }
        $this->expect(T_RETURN);
        $result = $this->expression();
        $this->expect(';');
        if ($this->peek() !== null || !is_array($result)) {
            throw new \RuntimeException('Unexpected executable Composer metadata.');
        }
        return $result;
    }

    private function expression(int $depth = 0): mixed
    {
        if ($depth > 64) {
            throw new \RuntimeException('Composer metadata exceeds its nesting limit.');
        }
        $value = $this->atom($depth + 1);
        while ($this->peek()?->text === '.') {
            $this->take();
            $suffix = $this->atom($depth + 1);
            if (!is_string($value) || !is_string($suffix)) {
                throw new \RuntimeException('Composer metadata concatenation requires strings.');
            }
            $value .= $suffix;
        }
        return $value;
    }

    private function atom(int $depth): mixed
    {
        $token = $this->take();
        if ($token->id === T_ARRAY || $token->text === '[') {
            $end = $token->text === '[' ? ']' : ')';
            if ($token->id === T_ARRAY) $this->expect('(');
            $result = [];
            while ($this->peek()?->text !== $end) {
                $key = $this->expression($depth);
                if ($this->peek()?->id === T_DOUBLE_ARROW) {
                    $this->take();
                    if (!is_int($key) && !is_string($key)) {
                        throw new \RuntimeException('Invalid Composer metadata array key.');
                    }
                    if (array_key_exists($key, $result)) {
                        throw new \RuntimeException('Duplicate Composer metadata array key.');
                    }
                    $result[$key] = $this->expression($depth);
                } else {
                    $result[] = $key;
                }
                if ($this->peek()?->text !== ',') break;
                $this->take();
            }
            $this->expect($end);
            return $result;
        }
        if ($token->id === T_CONSTANT_ENCAPSED_STRING && str_starts_with($token->text, "'")) {
            $literal = substr($token->text, 1, -1);
            $value = '';
            for ($index = 0, $length = strlen($literal); $index < $length; ++$index) {
                if ($literal[$index] === '\\' && isset($literal[$index + 1]) && in_array($literal[$index + 1], ["'", '\\'], true)) ++$index;
                $value .= $literal[$index];
            }
            return $value;
        }
        if ($token->id === T_DIR) return $this->directory;
        if ($token->id === T_VARIABLE && isset($this->variables[$token->text])) return $this->variables[$token->text];
        if ($token->id === T_LNUMBER && strspn($token->text, '0123456789') === strlen($token->text)) return (int) $token->text;
        if ($token->id === T_STRING) {
            $keyword = strtolower($token->text);
            if (in_array($keyword, ['true', 'false', 'null'], true)) {
                return match ($keyword) {'true' => true, 'false' => false, default => null};
            }
            if ($keyword === 'dirname') {
                $this->expect('(');
                $path = $this->expression($depth);
                $this->expect(')');
                if (is_string($path)) return dirname($path);
            }
        }
        throw new \RuntimeException('Unsupported executable syntax in Composer metadata.');
    }

    private function peek(): ?\PhpToken { return $this->tokens[$this->position] ?? null; }

    private function take(): \PhpToken
    {
        return $this->tokens[$this->position++] ?? throw new \RuntimeException('Truncated Composer metadata.');
    }

    private function expect(int|string $expected): void
    {
        $token = $this->take();
        if (is_int($expected) ? $token->id !== $expected : $token->text !== $expected) {
            throw new \RuntimeException('Unexpected syntax in Composer metadata.');
        }
    }
}
