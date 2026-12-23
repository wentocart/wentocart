<?php

namespace App\Domain\Cms;

/**
 * Structured visual block builder definitions & safe HTML renderer for CMS pages.
 */
final class CmsBlockCatalog
{
    /** @var list<string> */
    public const TYPES = [
        'hero',
        'rich_text',
        'product_grid',
        'banner_split',
        'faq',
        'video',
    ];

    /**
     * Normalize & sanitize incoming block structures from the visual builder.
     *
     * @param  list<array<string, mixed>>  $blocks
     * @return list<array<string, mixed>>
     */
    public static function sanitize(array $blocks): array
    {
        $clean = [];
        foreach ($blocks as $block) {
            if (! is_array($block)) {
                continue;
            }
            $type = (string) ($block['type'] ?? '');
            if (! in_array($type, self::TYPES, true)) {
                continue;
            }

            $props = is_array($block['props'] ?? null) ? $block['props'] : [];
            $clean[] = [
                'id' => (string) ($block['id'] ?? uniqid('blk_', true)),
                'type' => $type,
                'props' => $props,
            ];
        }

        return $clean;
    }

    /**
     * Render structured blocks to safe storefront HTML.
     *
     * @param  list<array<string, mixed>>  $blocks
     */
    public static function renderHtml(array $blocks): string
    {
        $html = '';
        foreach ($blocks as $block) {
            $type = (string) ($block['type'] ?? '');
            $props = is_array($block['props'] ?? null) ? $block['props'] : [];

            $html .= match ($type) {
                'hero' => '<section class="wento-block wento-block-hero"><h1>'.e((string) ($props['title'] ?? '')).'</h1><p>'.e((string) ($props['subtitle'] ?? '')).'</p></section>',
                'rich_text' => '<section class="wento-block wento-block-richtext">'.nl2br(e((string) ($props['body'] ?? ''))).'</section>',
                'banner_split' => '<section class="wento-block wento-block-split"><h2>'.e((string) ($props['heading'] ?? '')).'</h2><p>'.e((string) ($props['text'] ?? '')).'</p></section>',
                'faq' => self::renderFaq($props),
                default => '',
            };
        }

        return $html;
    }

    /** @param array<string, mixed> $props */
    private static function renderFaq(array $props): string
    {
        $items = is_array($props['items'] ?? null) ? $props['items'] : [];
        $out = '<section class="wento-block wento-block-faq">';
        foreach ($items as $item) {
            if (! is_array($item)) {
                continue;
            }
            $out .= '<details><summary>'.e((string) ($item['q'] ?? '')).'</summary><p>'.e((string) ($item['a'] ?? '')).'</p></details>';
        }

        return $out.'</section>';
    }
}
