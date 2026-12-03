<?php

namespace FriendsOfRedaxo\Mediaplace\Api;

use rex_api_function;
use rex_api_result;
use rex_extension;
use rex_extension_point;

/**
 * Zusätzliche Einträge anderer AddOns im Dreipunkt-Menü einer Kategorie (z. B. „Ordner schützen“).
 *
 * GET ?rex-api-call=mediaplace_category_actions&category_id=ID
 * → {"actions": [{label, icon, type: "link"|"post", url, confirm, tone}]}
 *
 * Extension Point MEDIAPLACE_CATEGORY_ACTIONS: Subject = Liste von Aktionen, Parameter category_id.
 * - type "link": öffnet url in einem neuen Tab
 * - type "post": MediaPlace schickt einen POST an url und erwartet JSON {ok: bool, message: string}; danach werden
 *   Schilder und Kategoriebaum neu geladen. Für Schreibaktionen trägt das AddOn selbst CSRF-Schutz in die url ein.
 */
class CategoryActions extends rex_api_function
{
    use CsrfProtection;

    protected const CSRF_READ_ONLY = true;

    public static function hasListeners(): bool
    {
        return rex_extension::isRegistered('MEDIAPLACE_CATEGORY_ACTIONS');
    }

    public function execute(): rex_api_result
    {
        \rex_response::cleanOutputBuffers();
        $categoryId = rex_request('category_id', 'int', -1);
        if (!\rex::getUser() || $categoryId < 0 || !\FriendsOfRedaxo\Mediaplace\MediaPermission::hasCategoryAccess($categoryId)) {
            \rex_response::sendJson(['actions' => []]);
            exit;
        }

        $actions = [];
        foreach ((array) rex_extension::registerPoint(new rex_extension_point('MEDIAPLACE_CATEGORY_ACTIONS', [], ['category_id' => $categoryId])) as $action) {
            if (!is_array($action) || '' === trim((string) ($action['label'] ?? '')) || '' === (string) ($action['url'] ?? '')) {
                continue;
            }
            $actions[] = [
                'label' => (string) $action['label'],
                'icon' => (string) ($action['icon'] ?? 'fa-solid fa-circle'),
                'type' => 'post' === ($action['type'] ?? 'link') ? 'post' : 'link',
                'url' => (string) $action['url'],
                'confirm' => (string) ($action['confirm'] ?? ''),
                'tone' => in_array($action['tone'] ?? '', ['warning', 'danger'], true) ? (string) $action['tone'] : '',
            ];
        }

        \rex_response::sendJson(['actions' => $actions]);
        exit;
    }
}
