<?php

namespace App\Service;

/**
 * Extracts and substitutes {{placeholder}} variables in contract template HTML.
 */
class ContractVariableService
{
    /**
     * Placeholders may contain unicode letters (ë, ç, ...), digits,
     * underscores and spaces: {{numri personal}}, {{emörtimi}}
     */
    private const PLACEHOLDER_PATTERN = '/\{\{\s*([^{}]+?)\s*\}\}/u';

    /**
     * Extract unique placeholder names from template content, in order of appearance.
     *
     * @return string[]
     */
    public function extractVariables(string $content): array
    {
        preg_match_all(self::PLACEHOLDER_PATTERN, $content, $matches);

        return array_values(array_unique($matches[1]));
    }

    /**
     * Substitute placeholders with values. Values are HTML-escaped.
     * Placeholders without a value are replaced with an empty string.
     */
    public function render(string $content, array $variables): string
    {
        return preg_replace_callback(
            self::PLACEHOLDER_PATTERN,
            fn (array $m) => htmlspecialchars((string) ($variables[$m[1]] ?? ''), ENT_QUOTES | ENT_HTML5, 'UTF-8'),
            $content
        );
    }

    /**
     * Render but keep unfilled placeholders visible (for the draft preview).
     */
    public function renderPreview(string $content, array $variables): string
    {
        return preg_replace_callback(
            self::PLACEHOLDER_PATTERN,
            function (array $m) use ($variables): string {
                if (array_key_exists($m[1], $variables) && $variables[$m[1]] !== '') {
                    return htmlspecialchars((string) $variables[$m[1]], ENT_QUOTES | ENT_HTML5, 'UTF-8');
                }

                return '<span style="background:#fff3c2;border:1px dashed #e0b800;border-radius:3px;padding:0 3px;font-weight:600">'
                    .htmlspecialchars($m[0], ENT_QUOTES | ENT_HTML5, 'UTF-8')
                    .'</span>';
            },
            $content
        );
    }

    /**
     * Check whether all extracted variables have non-empty values.
     *
     * @param string[] $required
     * @param array<string, string> $variables
     */
    public function isComplete(array $required, array $variables): bool
    {
        foreach ($required as $name) {
            if (!isset($variables[$name]) || trim((string) $variables[$name]) === '') {
                return false;
            }
        }

        return true;
    }
}
