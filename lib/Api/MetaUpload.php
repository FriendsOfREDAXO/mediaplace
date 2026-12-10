<?php

namespace FriendsOfRedaxo\Mediaplace\Api;

use FriendsOfRedaxo\Mediaplace\MediaPermission;
use FriendsOfRedaxo\Mediaplace\PdfoutIntegration;
use FriendsOfRedaxo\Mediaplace\RequiredFields;

/**
 * Angaben direkt nach dem Hochladen (modules/upload_meta.js): Titel, Beschreibung, Copyright … je Dateiart,
 * siehe RequiredFields (Einstellung required_fields).
 *
 * POST JSON { action: 'list', filenames: [...] }   → Dateien mit leeren Feldern, die abgefragt werden
 * POST JSON { action: 'save', items: [{ filename, values: { field: value } }] }
 * POST JSON { action: 'missing', filename }        → Bezeichnungen der leeren Pflichtfelder (Hinweis in der Detailansicht)
 */
class MetaUpload extends \rex_api_function
{
    use CsrfProtection;

    protected const CSRF_READ_ONLY = [];

    public function execute(): \rex_api_result
    {
        if (!\rex::getUser()) {
            $this->send(['error' => 'Unauthorized'], 401);
        }
        $body = json_decode((string) file_get_contents('php://input'), true);
        $body = is_array($body) ? $body : [];
        $action = (string) ($body['action'] ?? 'list');

        if ('missing' === $action) {
            $media = $this->media($body['filename'] ?? null);
            $this->send(['labels' => $media ? RequiredFields::missingRequiredLabels($media) : []]);
        }
        if (!RequiredFields::isActive()) {
            $this->send(['items' => []]);
        }
        if ('save' === $action) {
            $this->save(is_array($body['items'] ?? null) ? $body['items'] : []);
        }
        $this->list(is_array($body['filenames'] ?? null) ? $body['filenames'] : []);
    }

    /** @param array<mixed> $filenames */
    private function list(array $filenames): never
    {
        $fields = RequiredFields::fields();
        $items = [];
        foreach (array_slice($filenames, 0, 500) as $filename) {
            $media = $this->media($filename);
            $missing = $media ? RequiredFields::missing($media) : [];
            if (!$media || [] === $missing) {
                continue;
            }
            $itemFields = [];
            foreach ($missing as $name => $mode) {
                $itemFields[] = ['name' => $name, 'label' => $fields[$name]['label'], 'kind' => $fields[$name]['kind'], 'required' => 'required' === $mode];
            }
            $items[] = ['filename' => $media->getFileName(), 'original' => (string) $media->getOriginalFileName(), 'thumb' => $this->thumb($media), 'fields' => $itemFields];
        }
        $this->send(['items' => $items]);
    }

    /** @param array<mixed> $items */
    private function save(array $items): never
    {
        $saved = [];
        $errors = [];
        foreach (array_slice($items, 0, 500) as $item) {
            $media = is_array($item) ? $this->media($item['filename'] ?? null) : null;
            if (!$media) {
                continue;
            }
            $values = array_map('strval', array_filter(is_array($item['values'] ?? null) ? $item['values'] : [], 'is_scalar'));
            foreach (RequiredFields::missing($media) as $field => $mode) {
                if ('required' === $mode && '' === trim($values[$field] ?? '')) {
                    $errors[] = $media->getFileName();
                    continue 2;
                }
            }
            if (RequiredFields::write($media, $values)) {
                $saved[] = $media->getFileName();
            }
        }
        $this->send(['saved' => $saved, 'errors' => $errors]);
    }

    private function thumb(\rex_media $media): string
    {
        if ('pdf' === strtolower($media->getExtension()) && PdfoutIntegration::isThumbAvailable()) {
            return \rex_media_manager::getUrl(PdfoutIntegration::PDF_THUMB_TYPE, $media->getFileName(), $media->getUpdateDate(), false);
        }
        if ($media->isImage()) {
            return \rex_media_manager::getUrl('mediaplace_thumb', $media->getFileName(), $media->getUpdateDate(), false);
        }

        return '';
    }

    private function media(mixed $filename): ?\rex_media
    {
        $media = is_string($filename) && '' !== $filename ? \rex_media::get($filename) : null;

        return $media && MediaPermission::hasCategoryAccess($media->getCategoryId()) ? $media : null;
    }

    /** @param array<string, mixed> $data */
    private function send(array $data, int $status = 200): never
    {
        \rex_response::cleanOutputBuffers();
        \rex_response::setStatus($status);
        \rex_response::sendJson($data);
        exit;
    }
}
