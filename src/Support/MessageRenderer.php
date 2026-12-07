<?php

namespace Filament\TeamChat\Support;

use League\CommonMark\Environment\Environment;
use League\CommonMark\Event\DocumentParsedEvent;
use League\CommonMark\Extension\CommonMark\CommonMarkCoreExtension;
use League\CommonMark\Extension\CommonMark\Node\Inline\Image;
use League\CommonMark\Extension\CommonMark\Node\Inline\Link;
use League\CommonMark\Extension\GithubFlavoredMarkdownExtension;
use League\CommonMark\MarkdownConverter;
use League\CommonMark\Node\Inline\Text;

class MessageRenderer
{
    /**
     * Prefix of the signed marker stored in front of HTML produced by this renderer.
     *
     * The marker carries an HMAC of the HTML keyed with the application key, so HTML written by older
     * versions or by anyone without the key is never trusted and is rendered again from Markdown.
     */
    public const VERSION_MARKER = '<!--tc-render:2:';

    /**
     * Render a raw Markdown message body to HTML that is safe to output unescaped.
     *
     * Raw HTML in the body is escaped and unsafe link schemes (javascript:, vbscript:, file:, data:) are removed.
     *
     * @param  iterable<int|string, string>  $mentionedUsers  User names keyed by user ID
     */
    public function render(string $body, iterable $mentionedUsers = []): string
    {
        return $this->sign($this->limitHtml($this->highlightMentions($this->convert($body), $mentionedUsers), $body));
    }

    public function toHtml(string $body): string
    {
        return $this->sign($this->limitHtml($this->convert($body), $body));
    }

    /**
     * Return the stored HTML when its signed marker is valid, otherwise null.
     */
    public function verified(?string $storedHtml): ?string
    {
        $key = $this->signingKey();

        if ($key === null || $storedHtml === null || ! str_starts_with($storedHtml, self::VERSION_MARKER)) {
            return null;
        }

        $end = strpos($storedHtml, '-->');

        if ($end === false) {
            return null;
        }

        $signature = substr($storedHtml, strlen(self::VERSION_MARKER), $end - strlen(self::VERSION_MARKER));
        $html = substr($storedHtml, $end + 3);

        return hash_equals(hash_hmac('sha256', $html, $key), $signature) ? $storedHtml : null;
    }

    public function sign(string $html): string
    {
        $key = $this->signingKey();

        if ($key === null) {
            return $html;
        }

        return self::VERSION_MARKER.hash_hmac('sha256', $html, $key).'-->'.$html;
    }

    protected function signingKey(): ?string
    {
        $key = (string) config('app.key');

        return $key === '' ? null : 'team-chat-render|'.$key;
    }

    protected function convert(string $body): string
    {
        $environment = new Environment([
            'html_input' => 'escape',
            'allow_unsafe_links' => false,
            'max_nesting_level' => 10,
        ]);
        $environment->addExtension(new CommonMarkCoreExtension);
        $environment->addExtension(new GithubFlavoredMarkdownExtension);
        $environment->addEventListener(DocumentParsedEvent::class, function (DocumentParsedEvent $event): void {
            foreach ($event->getDocument()->iterator() as $node) {
                if ($node instanceof Image) {
                    $text = '';
                    foreach ($node->iterator() as $child) {
                        if ($child instanceof Text) {
                            $text .= $child->getLiteral();
                        }
                    }
                    $link = new Link($node->getUrl(), $text !== '' ? $text : $node->getUrl());
                    $node->replaceWith($link);
                    $node = $link;
                }

                if ($node instanceof Link && preg_match('/^([a-z][a-z0-9+.-]*):/i', trim($node->getUrl()), $matches)
                    && ! in_array(strtolower($matches[1]), ['http', 'https', 'mailto'], true)) {
                    foreach ($node->children() as $child) {
                        $node->insertBefore($child);
                    }
                    $node->detach();
                }
            }
        });

        return (string) (new MarkdownConverter($environment))->convert($body);
    }

    public function limitHtml(string $html, string $body): string
    {
        return strlen($html) > 60000 ? '<p>'.e($body).'</p>' : $html;
    }

    /**
     * Wrap @channel, @here and @username tokens in styled spans, touching only text between tags so markup and attributes are never altered.
     *
     * @param  iterable<int|string, string>  $mentionedUsers  User names keyed by user ID
     */
    public function highlightMentions(string $html, iterable $mentionedUsers = []): string
    {
        $users = collect($mentionedUsers)->flip()->all();

        $parts = preg_split('/(<[^>]*>)/', $html, -1, PREG_SPLIT_DELIM_CAPTURE);

        foreach ($parts as $index => $part) {
            if ($part === '' || str_starts_with($part, '<')) {
                continue;
            }

            $part = preg_replace_callback('/(?<![\p{L}\p{N}_.\-\/@])@([\p{L}\p{N}_]+)/u', function (array $match) use ($users): string {
                $name = $match[1];
                if (in_array($name, ['channel', 'here'], true)) {
                    return '<span class="tc-mention tc-mention--'.$name.'">@'.$name.'</span>';
                }

                return isset($users[$name])
                    ? '<span class="tc-mention tc-mention--user" data-user-id="'.e($users[$name]).'">@'.e($name).'</span>'
                    : $match[0];
            }, $part);

            $parts[$index] = $part;
        }

        return implode('', $parts);
    }
}
