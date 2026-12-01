<?php

namespace FriendsOfRedaxo\Mediaplace\Api;

use FriendsOfRedaxo\Mediaplace\AiAltTextWriter;
use FriendsOfRedaxo\Mediaplace\AltTextStatus;
use FriendsOfRedaxo\Mediaplace\MediaPermission;
use FriendsOfRedaxo\Mediaplace\MetainfoJsonStorage;

/**
 * ALT-Texte direkt nach dem Hochladen (modules/upload_alt.js), Einstellung alt_after_upload: off | ask | required.
 * Ziel ist das eigene ALT-Feld, falls aktiv, sonst med_alt (siehe AltTextStatus/AiAltTextWriter).
 *
 * POST JSON { action: 'list', filenames: [...] }  → Bilder ohne ALT-Text
 * POST JSON { action: 'save', items: [{ filename, texts: { clangId: text }, decorative }] }
 */
class AltUpload extends \rex_api_function
{
    use CsrfProtection;

    protected const CSRF_READ_ONLY = [];

    public function execute(): \rex_api_result
    {
        if (!\rex::getUser()) {
            $this->send(['error' => 'Unauthorized'], 401);
        }
        if ('off' === self::mode() || !AltTextStatus::hasAltField()) {
            $this->send(['items' => []]);
        }
        $body = json_decode((string) file_get_contents('php://input'), true);
        $body = is_array($body) ? $body : [];

        if ('save' === ($body['action'] ?? '')) {
            $this->save(is_array($body['items'] ?? null) ? $body['items'] : []);
        }
        $this->list(is_array($body['filenames'] ?? null) ? $body['filenames'] : []);
    }

    public static function mode(): string
    {
        $mode = (string) \rex_config::get('mediaplace', 'alt_after_upload', 'off');

        return in_array($mode, ['ask', 'required'], true) ? $mode : 'off';
    }

    /** @param array<mixed> $filenames */
    private function list(array $filenames): never
    {
        $items = [];
        foreach (array_slice($filenames, 0, 500) as $filename) {
            $media = $this->media($filename);
            if ($media && AltTextStatus::isMissing($media, MetainfoJsonStorage::loadFromMedia($media))) {
                $items[] = ['filename' => $media->getFileName(), 'title' => $media->getTitle(), 'texts' => $this->texts($media), 'thumb' => \rex_media_manager::getUrl('mediaplace_thumb', $media->getFileName(), $media->getUpdateDate(), false)];
            }
        }
        $clangs = [];
        foreach (AiAltTextWriter::resolveClangIds() as $id) {
            $clangs[] = ['id' => $id, 'name' => (string) \rex_clang::get($id)?->getName()];
        }
        $this->send(['mode' => self::mode(), 'items' => $items, 'clangs' => $clangs, 'decorative' => null !== AltTextStatus::resolveOwnAltField() || AltTextStatus::hasClassicDecorativeField()]);
    }

    /** @return array<string, string> vorhandene Texte je Sprache */
    private function texts(\rex_media $media): array
    {
        $own = AltTextStatus::resolveOwnAltField();
        if (null !== $own) {
            $value = MetainfoJsonStorage::getFieldValue(MetainfoJsonStorage::loadFromMedia($media), $own->getKey());
            $text = is_array($value) ? ($value['text'] ?? '') : '';
            if (is_array($text)) {
                return array_map('strval', $text);
            }

            return [(string) \rex_clang::getStartId() => (string) $text];
        }
        $raw = (string) $media->getValue('med_alt');
        if (\rex_addon::get('metainfo_lang_fields')->isAvailable() && class_exists('FriendsOfRedaxo\\MetaInfoLangFields\\MetainfoLangHelper')) {
            $out = [];
            foreach (\FriendsOfRedaxo\MetaInfoLangFields\MetainfoLangHelper::normalizeLanguageData($raw) as $item) {
                $out[(string) $item['clang_id']] = (string) $item['value'];
            }

            return $out;
        }

        return [(string) \rex_clang::getStartId() => $raw];
    }

    /** @param array<mixed> $items */
    private function save(array $items): never
    {
        $clangIds = array_map('strval', AiAltTextWriter::resolveClangIds());
        $saved = [];
        $errors = [];
        foreach (array_slice($items, 0, 500) as $item) {
            $media = is_array($item) ? $this->media($item['filename'] ?? null) : null;
            if (!$media) {
                continue;
            }
            $decorative = !empty($item['decorative']);
            $texts = [];
            foreach ($clangIds as $id) {
                $text = trim((string) ($item['texts'][$id] ?? ''));
                if ('' !== $text) {
                    $texts[$id] = mb_substr($text, 0, 500);
                }
            }
            if (!$decorative && 'required' === self::mode() && count($texts) < count($clangIds)) {
                $errors[] = $media->getFileName();
                continue;
            }
            if ($texts) {
                AiAltTextWriter::write($media, $texts);
            }
            if ($decorative) {
                AiAltTextWriter::writeDecorative(\rex_media::get($media->getFileName()) ?? $media, true);
            }
            if ($texts || $decorative) {
                $saved[] = $media->getFileName();
            }
        }
        $this->send(['saved' => $saved, 'errors' => $errors]);
    }

    private function media(mixed $filename): ?\rex_media
    {
        $media = is_string($filename) && '' !== $filename ? \rex_media::get($filename) : null;

        return $media && $media->isImage() && MediaPermission::hasCategoryAccess($media->getCategoryId()) ? $media : null;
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
