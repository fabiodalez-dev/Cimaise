<?php

declare(strict_types=1);

namespace App\Support;

final class Sanitizer
{
    /** Tags the admin editors can produce => attributes kept on them. */
    private const ALLOWED = [
        'p' => [], 'br' => [], 'hr' => [],
        'strong' => [], 'em' => [], 'b' => [], 'i' => [], 'u' => [], 's' => [],
        'ul' => [], 'ol' => [], 'li' => [], 'blockquote' => [],
        'h2' => [], 'h3' => [], 'h4' => [],
        'a' => ['href', 'title', 'target', 'rel'],
        'span' => ['class', 'style'],
        'table' => [], 'thead' => [], 'tbody' => [], 'tr' => [],
        'th' => ['colspan', 'rowspan'], 'td' => ['colspan', 'rowspan'],
    ];

    /** Removed with their content. Any other unknown tag only loses its wrapper. */
    private const DROPPED = [
        'script', 'style', 'iframe', 'frame', 'frameset', 'noframes', 'object', 'embed', 'applet',
        'noscript', 'template', 'svg', 'math', 'head', 'title', 'textarea', 'select', 'xmp', 'plaintext',
    ];

    /** Headings outside the allowed range keep their role. */
    private const RENAMED = ['h1' => 'h2', 'h5' => 'h4', 'h6' => 'h4', 'strike' => 's', 'del' => 's'];

    /**
     * Sanitize HTML content, allowing a safe subset of tags and attributes.
     * This prevents XSS by parsing the HTML and rebuilding it with a whitelist.
     */
    public static function html(string $dirtyHtml): string
    {
        $dirtyHtml = mb_scrub(str_replace("\0", '', $dirtyHtml), 'UTF-8');
        if (trim($dirtyHtml) === '') {
            return '';
        }

        // Without a declared charset libxml reads the input as Latin-1
        $source = '<!DOCTYPE html><html><head><meta http-equiv="Content-Type" content="text/html; charset=utf-8"></head><body>'
            . $dirtyHtml . '</body></html>';
        $dom = new \DOMDocument();
        $previous = libxml_use_internal_errors(true);
        $loaded = $dom->loadHTML($source, LIBXML_NONET);
        libxml_clear_errors();
        libxml_use_internal_errors($previous);

        $body = $loaded ? $dom->getElementsByTagName('body')->item(0) : null;
        if ($body === null) {
            return '';
        }

        self::sanitizeChildren($body);

        $cleanHtml = '';
        foreach ($body->childNodes as $node) {
            $cleanHtml .= $dom->saveHTML($node);
        }

        return $cleanHtml;
    }

    /**
     * Undo text that was read as Latin-1 and saved again as UTF-8, however many
     * times that happened ("perchÃ©" => "perché").
     *
     * Correct text can look damaged too: "café" followed by a no-break space
     * and "»" reads as one CJK character. So a sequence is converted only when
     * it cannot be real text: it starts with "Â" or "Ã", or holds a C1 control
     * character. The other sequences follow only when the whole text is made
     * of sequences and one of them is certain.
     */
    public static function repairEncoding(string $text): string
    {
        $sequence = '[\x{C2}-\x{DF}][\x{80}-\x{BF}]|[\x{E0}-\x{EF}][\x{80}-\x{BF}]{2}|[\x{F0}-\x{F4}][\x{80}-\x{BF}]{3}';
        $certain = '/^(?:[\x{C2}\x{C3}].|.+[\x{80}-\x{9F}].*|.*[\x{80}-\x{9F}])$/us';

        for ($pass = 0; $pass < 8; $pass++) {
            if (preg_match_all('/' . $sequence . '/u', $text, $found) < 1) {
                break;
            }
            $anyCertain = false;
            foreach ($found[0] as $match) {
                if (preg_match($certain, $match) === 1) {
                    $anyCertain = true;
                    break;
                }
            }
            if (!$anyCertain) {
                break;
            }
            $rest = preg_replace('/' . $sequence . '/u', '', $text);
            $whole = is_string($rest) && preg_match('/[^\x00-\x7F]/u', $rest) === 0;

            $fixed = preg_replace_callback(
                '/' . $sequence . '/u',
                static function (array $m) use ($whole, $certain): string {
                    if (!$whole && preg_match($certain, $m[0]) !== 1) {
                        return $m[0];
                    }
                    $bytes = mb_convert_encoding($m[0], 'ISO-8859-1', 'UTF-8');
                    return is_string($bytes) && mb_check_encoding($bytes, 'UTF-8') ? $bytes : $m[0];
                },
                $text
            );
            if ($fixed === null || $fixed === $text) {
                break;
            }
            $text = $fixed;
        }

        return $text;
    }

    private static function sanitizeChildren(\DOMNode $parent): void
    {
        foreach (iterator_to_array($parent->childNodes) as $node) {
            if ($node instanceof \DOMElement) {
                self::sanitizeElement($node);
            } elseif (!$node instanceof \DOMText) {
                // comments, processing instructions, CDATA
                $parent->removeChild($node);
            }
        }
    }

    private static function sanitizeElement(\DOMElement $node): void
    {
        $tag = strtolower($node->nodeName);
        $parent = $node->parentNode;
        if ($parent === null) {
            return;
        }
        if (in_array($tag, self::DROPPED, true)) {
            $parent->removeChild($node);
            return;
        }

        // Children first: an unwrapped tag must never release unchecked nodes
        self::sanitizeChildren($node);

        $target = self::RENAMED[$tag] ?? $tag;
        if (!isset(self::ALLOWED[$target])) {
            while ($node->firstChild !== null) {
                $parent->insertBefore($node->firstChild, $node);
            }
            $parent->removeChild($node);
            return;
        }
        if ($target !== $tag) {
            $renamed = $node->ownerDocument?->createElement($target);
            if (!$renamed instanceof \DOMElement) {
                $parent->removeChild($node);
                return;
            }
            while ($node->firstChild !== null) {
                $renamed->appendChild($node->firstChild);
            }
            $parent->replaceChild($renamed, $node);
            return; // the new element has no attributes
        }

        self::sanitizeAttributes($node, self::ALLOWED[$tag]);
    }

    /** @param list<string> $allowed */
    private static function sanitizeAttributes(\DOMElement $node, array $allowed): void
    {
        foreach (iterator_to_array($node->attributes) as $attr) {
            $name = strtolower($attr->nodeName);
            $value = (string)$attr->nodeValue;
            $keep = in_array($name, $allowed, true) && match ($name) {
                'href' => preg_match('~^(https?://|mailto:|tel:|/|#)~i', $value) === 1,
                'target' => in_array($value, ['_blank', '_self'], true),
                'colspan', 'rowspan' => preg_match('/^[1-9]\d{0,2}$/D', $value) === 1,
                // The editor writes underline and strikethrough this way
                'style' => preg_match('/^\s*text-decoration:\s*(underline|line-through)\s*;?\s*$/iD', $value) === 1,
                default => true,
            };
            if (!$keep) {
                $node->removeAttributeNode($attr);
            }
        }
        if ($node->getAttribute('target') === '_blank') {
            $node->setAttribute('rel', 'noopener noreferrer');
        }
    }
}
