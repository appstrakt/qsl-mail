<?php
declare(strict_types=1);

namespace QslMail;

/**
 * Page help, context tips and handbook for the current operator language.
 * Texts live in lang/<code>.php so another language is only a new file.
 * No tokens, passwords or other secrets.
 */
final class Help
{
    /** @return list<string> */
    public static function pageIds(): array
    {
        return [
            'overview',
            'received',
            'templates',
            'design',
            'designer',
            'protocol',
            'account',
            'users',
            'inbox',
            'notices',
            'backup',
            'requests',
            'login',
            'register',
            'preview',
            'confirm',
            'confirm_tnx',
            'handbook',
        ];
    }

    /**
     * @return array{title: string, intro: string, items: list<string>, short: bool}
     */
    public static function page(string $id): array
    {
        $pages = I18n::section('help');
        $page = $pages[$id] ?? null;
        if (!is_array($page)) {
            throw new \InvalidArgumentException(I18n::t('help.unknown_page'));
        }
        return [
            'title' => (string) ($page['title'] ?? $id),
            'intro' => (string) ($page['intro'] ?? ''),
            'items' => array_values(array_map('strval', is_array($page['items'] ?? null) ? $page['items'] : [])),
            'short' => !empty($page['short']),
        ];
    }

    public static function tip(string $id): string
    {
        $tips = I18n::section('tips');
        if (!isset($tips[$id]) || !is_string($tips[$id])) {
            throw new \InvalidArgumentException(I18n::t('help.unknown_tip'));
        }
        return $tips[$id];
    }

    /**
     * @return list<array{id: string, title: string, paragraphs: list<string>}>
     */
    public static function handbook(): array
    {
        $sections = I18n::section('handbook');
        $out = [];
        foreach ($sections as $section) {
            if (!is_array($section)) {
                continue;
            }
            $out[] = [
                'id' => (string) ($section['id'] ?? ''),
                'title' => (string) ($section['title'] ?? ''),
                'paragraphs' => array_values(array_map('strval', is_array($section['paragraphs'] ?? null) ? $section['paragraphs'] : [])),
            ];
        }
        return $out;
    }
}
