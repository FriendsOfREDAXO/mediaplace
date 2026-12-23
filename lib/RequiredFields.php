<?php

namespace FriendsOfRedaxo\Mediaplace;

/**
 * Angaben nach dem Hochladen: welche Felder bei welcher Dateiart abgefragt werden oder Pflicht sind (Einstellung
 * required_fields, eine Matrix Feld × Dateiart). Felder: Titel sowie Text-, Textarea- und Datums-Metainfofelder der
 * Medien (ohne ALT-Text, der hat seine eigene Abfrage, siehe Api\AltUpload). Datumsfelder speichern wie das
 * Metainfo-Feld „date“ einen Unix-Zeitstempel (Tagesbeginn); abgefragt wird mit <input type="date">.
 *
 * required_fields = { title: { documents: 'required', videos: 'ask' }, med_copyright: { images: 'ask' }, … }
 */
final class RequiredFields
{
    public const GROUPS = ['documents', 'images', 'videos'];
    public const MODES = ['ask', 'required'];

    /** Endungen je Dateiart, wie die Typ-Filter im Overlay (core.js TYPE_EXTENSIONS) */
    private const EXTENSIONS = [
        'images' => ['jpg', 'jpeg', 'png', 'gif', 'webp', 'avif', 'svg', 'bmp', 'tif', 'tiff', 'heic', 'heif'],
        'videos' => ['mp4', 'webm', 'ogv', 'ogg', 'mov', 'm4v', 'mpeg', 'mpg'],
        'documents' => ['pdf', 'doc', 'docx', 'xls', 'xlsx', 'ppt', 'pptx', 'odt', 'ods', 'odp', 'txt', 'csv', 'rtf'],
    ];

    /** Felder, die nicht in die Matrix gehören (eigene Abfrage bzw. kein Text) */
    private const EXCLUDED = ['med_alt', 'med_alt_decorative'];

    /** Dateiart einer Datei, null wenn sie keiner der Spalten angehört */
    public static function group(string $filename): ?string
    {
        $ext = strtolower(pathinfo($filename, PATHINFO_EXTENSION));
        foreach (self::EXTENSIONS as $group => $extensions) {
            if (in_array($ext, $extensions, true)) {
                return $group;
            }
        }

        return null;
    }

    /**
     * Felder der Matrix: Titel und Text-Metainfofelder.
     *
     * @return array<string, array{name: string, label: string, kind: string}>
     */
    public static function fields(): array
    {
        $fields = ['title' => ['name' => 'title', 'label' => \rex_i18n::msg('mediaplace_title'), 'kind' => 'text']];
        foreach (MetaBulk::fields() as $name => $field) {
            if (in_array($name, self::EXCLUDED, true) || !in_array($field['kind'], ['text', 'textarea'], true)) {
                continue;
            }
            $fields[$name] = ['name' => $name, 'label' => $field['label'], 'kind' => $field['kind']];
        }
        // Datumsfelder (Metainfo-Typ „date“) – MetaBulk kennt sie nicht, hier genügen Name und Bezeichnung
        if (\rex_addon::get('metainfo')->isAvailable()) {
            $columns = array_column(\rex_sql::showColumns(\rex::getTable('media')), 'name');
            foreach (Api\Schema::loadFields('med_') as $f) {
                $name = (string) $f['name'];
                if ('date' === $f['editor_kind'] && empty($f['readonly']) && in_array($name, $columns, true) && !in_array($name, self::EXCLUDED, true)) {
                    $fields[$name] = ['name' => $name, 'label' => (string) $f['label'], 'kind' => 'date'];
                }
            }
        }

        return $fields;
    }

    /**
     * Gespeicherte Matrix, bereinigt auf vorhandene Felder, Dateiarten und Modi.
     *
     * @return array<string, array<string, string>>
     */
    public static function matrix(): array
    {
        // Noch nie gespeichert (z. B. Update ohne Neuinstallation): Standardwerte aus package.yml
        $raw = \rex_config::has('mediaplace', 'required_fields')
            ? \rex_config::get('mediaplace', 'required_fields')
            : (\rex_addon::get('mediaplace')->getProperty('default_config')['required_fields'] ?? []);
        $raw = is_array($raw) ? $raw : [];
        $fields = self::fields();
        $out = [];
        foreach ($raw as $field => $groups) {
            if (!isset($fields[$field]) || !is_array($groups)) {
                continue;
            }
            foreach ($groups as $group => $mode) {
                if (in_array($group, self::GROUPS, true) && in_array($mode, self::MODES, true)) {
                    $out[$field][$group] = $mode;
                }
            }
        }

        return $out;
    }

    /** Ist überhaupt etwas eingestellt? */
    public static function isActive(): bool
    {
        return [] !== self::matrix();
    }

    /**
     * Abzufragende Felder einer Datei: Feldname => ask|required.
     *
     * @return array<string, string>
     */
    public static function forFile(string $filename): array
    {
        $group = self::group($filename);
        if (null === $group) {
            return [];
        }
        $out = [];
        foreach (self::matrix() as $field => $groups) {
            if (isset($groups[$group])) {
                $out[$field] = $groups[$group];
            }
        }

        return $out;
    }

    /**
     * Leere Felder einer Datei, die abgefragt werden oder Pflicht sind: Feldname => ask|required.
     *
     * @return array<string, string>
     */
    public static function missing(\rex_media $media): array
    {
        $out = [];
        foreach (self::forFile($media->getFileName()) as $field => $mode) {
            $value = trim((string) $media->getValue($field));
            // Datumsfelder: 0 bzw. leer = nicht gesetzt
            if ('' === $value || ('0' === $value && 'date' === (self::fields()[$field]['kind'] ?? ''))) {
                $out[$field] = $mode;
            }
        }

        return $out;
    }

    /**
     * Bezeichnungen der leeren Pflichtfelder einer Datei (für den Hinweis in der Detailansicht).
     *
     * @return list<string>
     */
    public static function missingRequiredLabels(\rex_media $media): array
    {
        $fields = self::fields();
        $labels = [];
        foreach (self::missing($media) as $field => $mode) {
            if ('required' === $mode) {
                $labels[] = $fields[$field]['label'];
            }
        }

        return $labels;
    }

    /**
     * Werte schreiben (nur Felder, die für die Datei abgefragt werden; leere Werte bleiben unverändert).
     *
     * @param array<string, string> $values
     * @return list<string> geschriebene Felder
     */
    public static function write(\rex_media $media, array $values): array
    {
        $allowed = self::forFile($media->getFileName());
        $fields = self::fields();
        $set = [];
        foreach ($values as $field => $value) {
            $value = trim((string) $value);
            if (isset($allowed[$field]) && '' !== $value && 'date' === ($fields[$field]['kind'] ?? '')) {
                $value = self::dateValue($value);
            }
            if (isset($allowed[$field]) && '' !== $value) {
                $set[$field] = mb_substr($value, 0, 'title' === $field ? 255 : 65000);
            }
        }
        if ([] === $set) {
            return [];
        }
        $sql = \rex_sql::factory();
        $sql->setTable(\rex::getTable('media'));
        $sql->setWhere(['id' => $media->getId()]);
        foreach ($set as $field => $value) {
            $sql->setValue($field, $value);
        }
        $sql->addGlobalUpdateFields();
        $sql->update();
        \rex_media_cache::delete($media->getFileName());
        \rex_extension::registerPoint(new \rex_extension_point('MEDIA_UPDATED', '', ['filename' => $media->getFileName(), 'id' => $media->getId()]));

        return array_keys($set);
    }

    /** JJJJ-MM-TT (input type="date") → Zeitstempel wie das Metainfo-Feld „date“; ungültig → '' */
    public static function dateValue(string $value): string
    {
        if (!preg_match('/^(\d{4})-(\d{2})-(\d{2})$/', $value, $m) || !checkdate((int) $m[2], (int) $m[3], (int) $m[1])) {
            return '';
        }

        return (string) mktime(0, 0, 0, (int) $m[2], (int) $m[3], (int) $m[1]);
    }
}
