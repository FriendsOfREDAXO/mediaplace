<?php

namespace FriendsOfRedaxo\Mediaplace;

/**
 * Massenbearbeitung von Metainfo-Feldern (med_*) für viele Dateien.
 *
 * Je Feld ein Modus:
 * - keep        unverändert (Feld wird nicht angefasst)
 * - fill_empty  nur leere Werte füllen
 * - overwrite   immer setzen
 * - append      Text anhängen (nur Text/Textarea, kein Duplikat)
 * - clear       leeren
 *
 * Geschrieben wird direkt per rex_sql (nur die geänderten Spalten), danach
 * Media-Cache löschen und MEDIA_UPDATED feuern – wie FocuspointIntegration::saveFocus().
 * Jeder Lauf protokolliert die alten Werte (data/meta_bulk/<run>.json) und
 * lässt sich rückgängig machen, solange die Werte seitdem nicht geändert wurden.
 */
final class MetaBulk
{
    public const MODES = ['keep', 'fill_empty', 'overwrite', 'append', 'clear'];

    /** Höchstzahl gespeicherter Läufe (ältere Protokolle werden gelöscht) */
    private const KEEP_RUNS = 20;

    /** Eigenes JSON-Feld von MediaPlace, wird über das Detail-Panel gepflegt */
    private const EXCLUDED = ['med_json_data'];

    /** @var array<string, array<string, mixed>>|null */
    private static ?array $fields = null;

    /**
     * Felder, die sich in der Massenbearbeitung setzen lassen.
     *
     * @return array<string, array{name: string, label: string, kind: string, options: list<array{label: string, value: string}>, restrictions: list<int>}>
     */
    public static function fields(): array
    {
        if (null !== self::$fields) {
            return self::$fields;
        }
        self::$fields = [];
        if (!\rex_addon::get('metainfo')->isAvailable()) {
            return self::$fields;
        }
        $columns = array_column(\rex_sql::showColumns(\rex::getTable('media')), 'name');
        foreach (\FriendsOfRedaxo\Mediaplace\Api\Schema::loadFields('med_') as $f) {
            $name = (string) $f['name'];
            if (in_array($name, self::EXCLUDED, true) || !in_array($name, $columns, true) || !empty($f['readonly'])) {
                continue;
            }
            $options = array_values(array_filter((array) $f['options'], static fn (array $o): bool => '__sql__' !== $o['value']));
            if ([] === $options && (array) $f['options'] !== []) {
                continue; // Optionen per SQL-Abfrage: nicht unterstützt
            }
            $kind = match ((string) $f['editor_kind']) {
                'text' => 'text',
                'textarea' => 'textarea',
                'select', 'radio' => $f['multiple'] ? 'multi' : 'single',
                'checkbox' => [] === $options ? 'flag' : 'multi',
                default => '',
            };
            if ('' === $kind || (in_array($kind, ['single', 'multi'], true) && [] === $options)) {
                continue;
            }
            $restrictions = array_values(array_filter(array_map('intval', explode('|', trim((string) $f['restrictions'], '|'))), static fn (int $id): bool => $id > 0));
            self::$fields[$name] = [
                'name' => $name,
                'label' => (string) $f['label'],
                'kind' => $kind,
                'options' => $options,
                'restrictions' => $restrictions,
            ];
        }
        return self::$fields;
    }

    /**
     * Änderungen aus dem Request prüfen: nur bekannte Felder, gültige Modi und Werte.
     *
     * @param mixed $raw [{field, mode, value}]
     * @return list<array{field: string, mode: string, value: string}>
     */
    public static function normalizeChanges($raw): array
    {
        $fields = self::fields();
        $out = [];
        foreach (is_array($raw) ? $raw : [] as $c) {
            if (!is_array($c)) {
                continue;
            }
            $name = (string) ($c['field'] ?? '');
            $mode = (string) ($c['mode'] ?? 'keep');
            if (!isset($fields[$name]) || !in_array($mode, self::MODES, true) || 'keep' === $mode) {
                continue;
            }
            $field = $fields[$name];
            if ('append' === $mode && !in_array($field['kind'], ['text', 'textarea'], true)) {
                continue;
            }
            $value = 'clear' === $mode ? '' : self::encode($field, $c['value'] ?? '');
            if ('clear' !== $mode && '' === $value) {
                continue; // leerer Wert zum Setzen/Füllen: nichts zu tun (dafür gibt es „leeren“)
            }
            $out[] = ['field' => $name, 'mode' => $mode, 'value' => $value];
        }
        return $out;
    }

    /**
     * Wert im Speicherformat von metainfo: mehrwertige Felder als |a|b|.
     *
     * @param array{kind: string, options: list<array{label: string, value: string}>} $field
     * @param mixed $value
     */
    private static function encode(array $field, $value): string
    {
        $allowed = array_column($field['options'], 'value');
        switch ($field['kind']) {
            case 'text':
                return trim(str_replace(["\r", "\n"], ' ', (string) $value));
            case 'textarea':
                return trim(str_replace("\r\n", "\n", (string) $value));
            case 'single':
                return in_array((string) $value, $allowed, true) ? (string) $value : '';
            case 'flag':
                return in_array((string) $value, ['1', 'true', 'on'], true) ? '|1|' : '';
            case 'multi':
                $values = array_values(array_intersect($allowed, array_map('strval', (array) $value)));
                return [] === $values ? '' : '|' . implode('|', $values) . '|';
        }
        return '';
    }

    /** Leer im Sinne von „noch nicht vergeben“ */
    private static function isEmpty(?string $value): bool
    {
        return null === $value || '' === trim($value, " \t\n\r\0\x0B|");
    }

    /**
     * Neuer Wert eines Feldes oder null, wenn sich nichts ändert.
     *
     * @param array{field: string, mode: string, value: string} $change
     */
    private static function newValue(array $change, ?string $current): ?string
    {
        $current ??= '';
        $kind = self::fields()[$change['field']]['kind'];
        switch ($change['mode']) {
            case 'fill_empty':
                return self::isEmpty($current) ? $change['value'] : null;
            case 'overwrite':
                return $current === $change['value'] ? null : $change['value'];
            case 'clear':
                return self::isEmpty($current) && '' === $current ? null : '';
            case 'append':
                if (self::isEmpty($current)) {
                    return $change['value'];
                }
                if (str_contains($current, $change['value'])) {
                    return null; // schon enthalten: bei wiederholten Läufen nicht doppelt anhängen
                }
                return rtrim($current) . ('textarea' === $kind ? "\n" : ' ') . $change['value'];
        }
        return null;
    }

    /**
     * Ziel-Dateien als Zeilen (id, filename, category_id + betroffene Spalten).
     *
     * @param array{files?: list<string>, category_id?: int} $scope
     * @param list<string> $columns
     * @return array{rows: list<array<string, mixed>>, total: int}
     */
    public static function rows(array $scope, array $columns, int $offset, int $limit): array
    {
        $cols = implode(', ', array_map(static fn (string $c): string => '`' . $c . '`', array_unique(array_merge(['id', 'filename', 'category_id'], $columns))));
        $sql = \rex_sql::factory();
        $table = \rex::getTable('media');
        if (isset($scope['files'])) {
            $files = array_slice($scope['files'], $offset, $limit);
            if ([] === $files) {
                return ['rows' => [], 'total' => count($scope['files'])];
            }
            $in = implode(',', array_fill(0, count($files), '?'));
            return ['rows' => $sql->getArray('SELECT ' . $cols . ' FROM ' . $table . ' WHERE filename IN (' . $in . ') ORDER BY id', $files), 'total' => count($scope['files'])];
        }
        $cat = (int) ($scope['category_id'] ?? -1);
        $total = (int) $sql->getArray('SELECT COUNT(*) c FROM ' . $table . ' WHERE category_id = ?', [$cat])[0]['c'];
        $rows = $sql->getArray('SELECT ' . $cols . ' FROM ' . $table . ' WHERE category_id = ? ORDER BY id LIMIT ' . max(0, $offset) . ', ' . max(1, $limit), [$cat]);
        return ['rows' => $rows, 'total' => $total];
    }

    /**
     * Was würde sich ändern? Zählt je Feld geänderte und übersprungene Dateien.
     *
     * @param array{files?: list<string>, category_id?: int} $scope
     * @param list<array{field: string, mode: string, value: string}> $changes
     * @return array{total: int, files_changed: int, denied: int, fields: list<array{field: string, label: string, change: int, skip: int, not_applicable: int}>}
     */
    public static function preview(array $scope, array $changes): array
    {
        $fields = self::fields();
        $stats = [];
        foreach ($changes as $c) {
            $stats[$c['field']] = ['field' => $c['field'], 'label' => $fields[$c['field']]['label'], 'change' => 0, 'skip' => 0, 'not_applicable' => 0];
        }
        $filesChanged = 0;
        $denied = 0;
        $total = 0;
        $offset = 0;
        do {
            $batch = self::rows($scope, array_column($changes, 'field'), $offset, 500);
            $total = $batch['total'];
            foreach ($batch['rows'] as $row) {
                if (!MediaPermission::hasCategoryAccess((int) $row['category_id'])) {
                    ++$denied;
                    continue;
                }
                $any = false;
                foreach ($changes as $c) {
                    if (!self::applies($c['field'], (int) $row['category_id'])) {
                        ++$stats[$c['field']]['not_applicable'];
                    } elseif (null !== self::newValue($c, $row[$c['field']])) {
                        ++$stats[$c['field']]['change'];
                        $any = true;
                    } else {
                        ++$stats[$c['field']]['skip'];
                    }
                }
                $filesChanged += $any ? 1 : 0;
            }
            $offset += 500;
        } while ($offset < $total && [] !== $batch['rows']);

        return ['total' => $total, 'files_changed' => $filesChanged, 'denied' => $denied, 'fields' => array_values($stats)];
    }

    /** Feld gilt laut metainfo nur für bestimmte Medienkategorien */
    private static function applies(string $field, int $categoryId): bool
    {
        $restrictions = self::fields()[$field]['restrictions'];
        return [] === $restrictions || in_array($categoryId, $restrictions, true);
    }

    /**
     * Einen Abschnitt anwenden und protokollieren.
     *
     * @param array{files?: list<string>, category_id?: int} $scope
     * @param list<array{field: string, mode: string, value: string}> $changes
     * @return array{run: string, processed: int, changed: int, total: int, next_offset: int, errors: list<array{filename: string, message: string}>}
     */
    public static function applyBatch(string $run, array $scope, array $changes, int $offset, int $limit): array
    {
        $log = '' !== $run ? self::loadRun($run) : null;
        if (null === $log) {
            $run = date('Ymd-His') . '-' . bin2hex(random_bytes(3));
            $user = \rex::getUser();
            $log = [
                'id' => $run,
                'created' => date('c'),
                'user' => $user ? $user->getLogin() : '',
                'scope' => isset($scope['files']) ? ['files' => count($scope['files'])] : ['category_id' => (int) $scope['category_id']],
                'changes' => $changes,
                'old' => [],
                'new' => [],
                'undone' => false,
            ];
        }

        $batch = self::rows($scope, array_column($changes, 'field'), $offset, $limit);
        $changed = 0;
        $errors = [];
        foreach ($batch['rows'] as $row) {
            $filename = (string) $row['filename'];
            if (!MediaPermission::hasCategoryAccess((int) $row['category_id'])) {
                continue;
            }
            $set = [];
            foreach ($changes as $c) {
                if (!self::applies($c['field'], (int) $row['category_id'])) {
                    continue;
                }
                $new = self::newValue($c, $row[$c['field']]);
                if (null !== $new) {
                    $set[$c['field']] = $new;
                }
            }
            if ([] === $set) {
                continue;
            }
            try {
                self::write($filename, (int) $row['id'], $set);
                foreach ($set as $col => $new) {
                    $log['old'][$filename][$col] = (string) ($row[$col] ?? '');
                    $log['new'][$filename][$col] = $new;
                }
                ++$changed;
            } catch (\Throwable $e) {
                $errors[] = ['filename' => $filename, 'message' => \rex_escape($filename) . ': ' . \rex_escape($e->getMessage())];
            }
        }
        $log['count'] = count($log['new']);
        self::saveRun($log);

        return [
            'run' => $run,
            'processed' => count($batch['rows']),
            'changed' => $changed,
            'total' => $batch['total'],
            'next_offset' => $offset + $limit,
            'errors' => $errors,
        ];
    }

    /**
     * Einen Lauf (abschnittsweise) zurücknehmen. Werte, die seitdem jemand anders
     * geändert hat, bleiben unangetastet und werden als Konflikt gezählt.
     *
     * @return array{restored: int, conflicts: int, total: int, next_offset: int}
     */
    public static function undoBatch(string $run, int $offset, int $limit): array
    {
        $log = self::loadRun($run);
        if (null === $log) {
            throw new \RuntimeException('Unknown run');
        }
        $files = array_keys($log['new']);
        $slice = array_slice($files, $offset, $limit);
        $restored = 0;
        $conflicts = 0;
        if ([] !== $slice) {
            $columns = array_values(array_unique(array_merge(...array_map(static fn (string $f): array => array_keys($log['new'][$f]), $slice))));
            $columns = array_values(array_intersect($columns, array_keys(self::fields())));
            $rows = [] === $columns ? ['rows' => []] : self::rows(['files' => $slice], $columns, 0, count($slice));
            foreach ($rows['rows'] as $row) {
                $filename = (string) $row['filename'];
                if (!MediaPermission::hasCategoryAccess((int) $row['category_id'])) {
                    continue;
                }
                $set = [];
                foreach ($log['new'][$filename] as $col => $new) {
                    if (!in_array($col, $columns, true)) {
                        continue;
                    }
                    if ((string) ($row[$col] ?? '') === (string) $new) {
                        $set[$col] = (string) $log['old'][$filename][$col];
                    } else {
                        ++$conflicts;
                    }
                }
                if ([] !== $set) {
                    self::write($filename, (int) $row['id'], $set);
                    ++$restored;
                }
            }
        }
        if ($offset + $limit >= count($files)) {
            $log['undone'] = true;
            self::saveRun($log);
        }
        return ['restored' => $restored, 'conflicts' => $conflicts, 'total' => count($files), 'next_offset' => $offset + $limit];
    }

    /**
     * Letzte Läufe für die Liste „Rückgängig machen“.
     *
     * @return list<array{id: string, created: string, user: string, count: int, scope: array<string, int>, fields: list<string>, undone: bool}>
     */
    public static function runs(): array
    {
        $out = [];
        $fields = self::fields();
        foreach (self::runFiles() as $file) {
            $log = json_decode((string) \rex_file::get($file), true);
            if (!is_array($log)) {
                continue;
            }
            $out[] = [
                'id' => (string) $log['id'],
                'created' => (string) $log['created'],
                'user' => (string) $log['user'],
                'count' => (int) ($log['count'] ?? 0),
                'scope' => (array) $log['scope'],
                'fields' => array_map(static fn (array $c): string => ($fields[$c['field']]['label'] ?? $c['field']), (array) $log['changes']),
                'undone' => (bool) ($log['undone'] ?? false),
            ];
        }
        return $out;
    }

    /** @param array<string, string> $set */
    private static function write(string $filename, int $id, array $set): void
    {
        $sql = \rex_sql::factory();
        $sql->setTable(\rex::getTable('media'));
        $sql->setWhere(['id' => $id]);
        foreach ($set as $col => $value) {
            $sql->setValue($col, $value);
        }
        $sql->addGlobalUpdateFields();
        $sql->update();
        \rex_media_cache::delete($filename);
        \rex_extension::registerPoint(new \rex_extension_point('MEDIA_UPDATED', '', ['filename' => $filename, 'id' => $id]));
    }

    private static function runDir(): string
    {
        return \rex_path::addonData('mediaplace', 'meta_bulk/');
    }

    /** @return list<string> neueste zuerst */
    private static function runFiles(): array
    {
        $files = glob(self::runDir() . '*.json') ?: [];
        rsort($files);
        return $files;
    }

    /** @return array<string, mixed>|null */
    private static function loadRun(string $run): ?array
    {
        if (1 !== preg_match('/^\d{8}-\d{6}-[0-9a-f]{6}$/', $run)) {
            return null;
        }
        $log = json_decode((string) \rex_file::get(self::runDir() . $run . '.json'), true);
        return is_array($log) ? $log : null;
    }

    /** @param array<string, mixed> $log */
    private static function saveRun(array $log): void
    {
        \rex_file::put(self::runDir() . $log['id'] . '.json', (string) json_encode($log, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES));
        foreach (array_slice(self::runFiles(), self::KEEP_RUNS) as $old) {
            \rex_file::delete($old);
        }
    }
}
