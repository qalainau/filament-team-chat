<?php

namespace Filament\TeamChat\Support;

use Illuminate\Support\Str;

class MessageRenderer
{
    /**
     * Render a raw Markdown message body to HTML that is safe to output unescaped.
     *
     * Raw HTML in the body is escaped and unsafe link schemes (javascript:, vbscript:, file:, data:) are removed.
     *
     * @param  iterable<int|string, string>  $mentionedUsers  User names keyed by user ID
     */
    public function render(string $body, iterable $mentionedUsers = []): string
    {
        return $this->highlightMentions($this->toHtml($body), $mentionedUsers);
    }

    public function toHtml(string $body): string
    {
        return Str::markdown($body, [
            'html_input' => 'escape',
            'allow_unsafe_links' => false,
        ]);
    }

    /**
     * Wrap @channel, @here and @username tokens in styled spans, touching only text between tags so markup and attributes are never altered.
     *
     * @param  iterable<int|string, string>  $mentionedUsers  User names keyed by user ID
     */
    public function highlightMentions(string $html, iterable $mentionedUsers = []): string
    {
        $replacements = [
            '/@channel\b/' => '<span class="tc-mention tc-mention--channel">@channel</span>',
            '/@here\b/' => '<span class="tc-mention tc-mention--here">@here</span>',
        ];

        foreach ($mentionedUsers as $userId => $userName) {
            if (in_array($userName, ['channel', 'here'], true)) {
                continue;
            }

            $replacements['/@'.preg_quote($userName, '/').'\b/'] = '<span class="tc-mention tc-mention--user" data-user-id="'.e($userId).'">@'.e($userName).'</span>';
        }

        $parts = preg_split('/(<[^>]*>)/', $html, -1, PREG_SPLIT_DELIM_CAPTURE);

        foreach ($parts as $index => $part) {
            if ($part === '' || str_starts_with($part, '<')) {
                continue;
            }

            foreach ($replacements as $pattern => $replacement) {
                $part = preg_replace_callback($pattern, fn (): string => $replacement, $part);
            }

            $parts[$index] = $part;
        }

        return implode('', $parts);
    }
}
