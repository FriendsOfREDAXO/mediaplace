<?php

namespace FriendsOfRedaxo\Mediaplace\Api;

use FriendsOfRedaxo\Mediaplace\MediaPermission;
use rex_api_function;
use rex_api_result;

/**
 * Massenbearbeitung von Metadaten (med_*-Felder) für eine Auswahl oder alle
 * Dateien einer Kategorie, siehe \FriendsOfRedaxo\Mediaplace\MetaBulk.
 *
 * GET  ?action=fields                      -> bearbeitbare Felder
 * GET  ?action=runs                        -> letzte Läufe (für „Rückgängig“)
 * POST {action: preview, scope, changes}   -> was würde sich ändern
 * POST {action: apply, scope, changes, run, offset, limit} -> Abschnitt anwenden
 * POST {action: undo, run, offset, limit}  -> Abschnitt zurücknehmen
 *
 * scope: {files: [...]} oder {category_id: n}
 * changes: [{field, mode, value}], mode: fill_empty|overwrite|append|clear
 *
 * Gleiche Schranke wie die übrigen Massenaktionen: mediaplace[bulk_operations]
 * plus Kategorie-Zugriff je Datei.
 */
class MetaBulk extends rex_api_function
{
    use CsrfProtection;

    /** Lesende GET-Anfragen ohne CSRF-Token, siehe CsrfProtection */
    protected const CSRF_READ_ONLY = ['action' => ['fields', 'runs']];

    // Siehe Api\MediaList::$published-Kommentar
    protected $published = true;

    private const LIMIT_DEFAULT = 100;
    private const LIMIT_MAX = 500;
    private const FILES_MAX = 5000;

    public function execute(): rex_api_result
    {
        \rex_response::cleanOutputBuffers();

        if (!\rex::getUser()) {
            $this->fail(\rex_response::HTTP_UNAUTHORIZED, 'Unauthorized');
        }
        if (!MediaPermission::hasBulkOperationsAccess() || !\rex_addon::get('metainfo')->isAvailable()) {
            $this->fail(\rex_response::HTTP_FORBIDDEN, 'Permission denied');
        }

        if ('get' === rex_request_method()) {
            $action = rex_request('action', 'string', 'fields');
            if ('runs' === $action) {
                \rex_response::sendJson(['runs' => \FriendsOfRedaxo\Mediaplace\MetaBulk::runs()]);
                exit;
            }
            \rex_response::sendJson(['fields' => array_values(\FriendsOfRedaxo\Mediaplace\MetaBulk::fields())]);
            exit;
        }

        $body = json_decode((string) file_get_contents('php://input'), true);
        $body = is_array($body) ? $body : [];
        $action = (string) ($body['action'] ?? '');
        $offset = max(0, (int) ($body['offset'] ?? 0));
        $limit = max(1, min(self::LIMIT_MAX, (int) ($body['limit'] ?? self::LIMIT_DEFAULT)));

        try {
            if ('undo' === $action) {
                \rex_response::sendJson(\FriendsOfRedaxo\Mediaplace\MetaBulk::undoBatch((string) ($body['run'] ?? ''), $offset, $limit));
                exit;
            }

            $scope = $this->scope($body['scope'] ?? null);
            $changes = \FriendsOfRedaxo\Mediaplace\MetaBulk::normalizeChanges($body['changes'] ?? []);
            if ([] === $changes) {
                $this->fail(\rex_response::HTTP_BAD_REQUEST, 'No changes');
            }

            switch ($action) {
                case 'preview':
                    \rex_response::sendJson(\FriendsOfRedaxo\Mediaplace\MetaBulk::preview($scope, $changes));
                    break;
                case 'apply':
                    \rex_response::sendJson(\FriendsOfRedaxo\Mediaplace\MetaBulk::applyBatch((string) ($body['run'] ?? ''), $scope, $changes, $offset, $limit));
                    break;
                default:
                    $this->fail(\rex_response::HTTP_BAD_REQUEST, 'Unknown action');
            }
        } catch (\Throwable $e) {
            $this->fail(\rex_response::HTTP_INTERNAL_ERROR, $e->getMessage());
        }
        exit;
    }

    /**
     * @param mixed $raw
     * @return array{files: list<string>}|array{category_id: int}
     */
    private function scope($raw): array
    {
        $raw = is_array($raw) ? $raw : [];
        if (isset($raw['files']) && is_array($raw['files'])) {
            $files = array_values(array_unique(array_filter(array_map('strval', $raw['files']), static fn (string $f): bool => '' !== $f)));
            if ([] === $files || count($files) > self::FILES_MAX) {
                $this->fail(\rex_response::HTTP_BAD_REQUEST, 'Invalid selection');
            }
            return ['files' => $files];
        }
        $cat = (int) ($raw['category_id'] ?? -1);
        // Wurzel („kein Ordner“) wie bei CategoryBulk ausgenommen
        if ($cat <= 0 || !MediaPermission::hasCategoryAccess($cat)) {
            $this->fail(\rex_response::HTTP_FORBIDDEN, 'Permission denied');
        }
        return ['category_id' => $cat];
    }

    private function fail(string $status, string $message): never
    {
        \rex_response::setStatus($status);
        \rex_response::sendJson(['error' => $message]);
        exit;
    }
}
