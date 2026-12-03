<?php

namespace FriendsOfRedaxo\Mediaplace\Api;

use rex_api_function;
use rex_api_result;
use rex_extension;
use rex_extension_point;

/**
 * Schilder anderer AddOns an Dateien und Kategorien (z. B. „geschützt“, „geteilt“).
 *
 * GET ?rex-api-call=mediaplace_badges&filenames=a.jpg,b.pdf&categories=3,7
 * → {"files": {"a.jpg": [{icon, label, tone}]}, "categories": {"3": [{icon, label, tone}]}}
 *
 * Extension Points (Subject: Map Name/ID → Liste von Schildern, Parameter filenames bzw. category_ids):
 *  - MEDIAPLACE_FILE_BADGES
 *  - MEDIAPLACE_CATEGORY_BADGES
 * Ein Schild: ['icon' => 'fa-solid fa-lock', 'label' => 'Geschützt: Presse', 'tone' => 'warning'|'info'|'default'].
 */
class Badges extends rex_api_function
{
    use CsrfProtection;

    /** Lesende GET-Anfragen ohne CSRF-Token, siehe CsrfProtection */
    protected const CSRF_READ_ONLY = true;

    private const MAX_ITEMS = 300;

    public static function hasListeners(): bool
    {
        return rex_extension::isRegistered('MEDIAPLACE_FILE_BADGES') || rex_extension::isRegistered('MEDIAPLACE_CATEGORY_BADGES');
    }

    public function execute(): rex_api_result
    {
        \rex_response::cleanOutputBuffers();

        if (!\rex::getUser()) {
            \rex_response::setStatus(\rex_response::HTTP_UNAUTHORIZED);
            \rex_response::sendJson(['error' => 'Unauthorized']);
            exit;
        }

        $filenames = [];
        foreach (array_slice(explode(',', rex_request('filenames', 'string', '')), 0, self::MAX_ITEMS) as $filename) {
            $filename = trim($filename);
            $media = '' !== $filename ? \rex_media::get($filename) : null;
            if ($media && \FriendsOfRedaxo\Mediaplace\MediaPermission::hasCategoryAccess($media->getCategoryId())) {
                $filenames[] = $filename;
            }
        }
        $categoryIds = [];
        foreach (array_slice(explode(',', rex_request('categories', 'string', '')), 0, self::MAX_ITEMS) as $id) {
            $id = (int) $id;
            if ($id > 0 && \FriendsOfRedaxo\Mediaplace\MediaPermission::hasCategoryAccess($id)) {
                $categoryIds[] = $id;
            }
        }

        $files = [] !== $filenames ? rex_extension::registerPoint(new rex_extension_point('MEDIAPLACE_FILE_BADGES', [], ['filenames' => $filenames])) : [];
        $categories = [] !== $categoryIds ? rex_extension::registerPoint(new rex_extension_point('MEDIAPLACE_CATEGORY_BADGES', [], ['category_ids' => $categoryIds])) : [];

        \rex_response::sendJson([
            'files' => self::clean((array) $files, array_flip($filenames)),
            'categories' => self::clean((array) $categories, array_flip(array_map('strval', $categoryIds))),
        ]);
        exit;
    }

    /**
     * @param array<array-key, mixed> $map
     * @param array<array-key, int> $allowed
     * @return array<string, list<array{icon: string, label: string, tone: string}>>
     */
    private static function clean(array $map, array $allowed): array
    {
        $out = [];
        foreach ($map as $key => $badges) {
            if (!isset($allowed[(string) $key]) || !is_array($badges)) {
                continue;
            }
            foreach ($badges as $badge) {
                if (!is_array($badge) || '' === trim((string) ($badge['label'] ?? ''))) {
                    continue;
                }
                $tone = (string) ($badge['tone'] ?? 'default');
                $out[(string) $key][] = [
                    'icon' => (string) ($badge['icon'] ?? 'fa-solid fa-circle-info'),
                    'label' => (string) $badge['label'],
                    'tone' => in_array($tone, ['warning', 'info', 'default'], true) ? $tone : 'default',
                ];
            }
        }

        return $out;
    }
}
