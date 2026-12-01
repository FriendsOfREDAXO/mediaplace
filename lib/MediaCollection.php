<?php

namespace FriendsOfRedaxo\Mediaplace;

use Collator;
use rex;
use rex_addon;
use rex_config;
use rex_i18n;
use rex_media;
use rex_sql;

/**
 * Sammlungen in Ausgaben verwenden (Galerien in Modulen und Elementen) und Medien sortieren.
 *
 * Gespeichert wird die Id der Sammlung: Sie bleibt beim Umbenennen gleich. Zum Frontend gehört keine Rechteprüfung –
 * wer eine Sammlung in eine Galerie einsetzt, veröffentlicht ihren Inhalt.
 */
final class MediaCollection
{
    public const SORT_NONE = '';
    public const SORT_DATE_DESC = 'date_desc';
    public const SORT_DATE_ASC = 'date_asc';
    public const SORT_TITLE_ASC = 'title_asc';
    public const SORT_TITLE_DESC = 'title_desc';

    private const IMAGE = ['jpg', 'jpeg', 'png', 'gif', 'webp', 'avif', 'svg'];
    private const VIDEO = ['mp4', 'webm', 'ogv', 'mov', 'm4v'];

    /** Sammlungen eingeschaltet? */
    public static function isAvailable(): bool
    {
        return rex_addon::get('mediaplace')->isAvailable() && !rex_config::get('mediaplace', 'disable_collections', false);
    }

    /**
     * Auswahl für Formulare: Id => „Name (Anzahl)“.
     *
     * @return array<string, string>
     */
    public static function choices(string $emptyLabel = ''): array
    {
        $choices = ['' => '' !== $emptyLabel ? $emptyLabel : rex_i18n::rawMsg('mediaplace_collection_choose')];
        if (!self::isAvailable()) {
            return $choices;
        }
        $counts = [];
        foreach (rex_sql::factory()->getArray(
            'SELECT mt.tag_name, COUNT(DISTINCT mt.filename) n FROM ' . rex::getTable('mediaplace_media_tags') . ' mt WHERE mt.tag_name LIKE ? GROUP BY mt.tag_name',
            [SystemTagManager::COLLECTION_PREFIX . '%'],
        ) as $row) {
            $counts[(string) $row['tag_name']] = (int) $row['n'];
        }
        $names = [];
        foreach (self::rows() as $id => $tagName) {
            $names[(string) $id] = self::label($tagName) . ' (' . ($counts[$tagName] ?? 0) . ')';
        }
        asort($names, SORT_NATURAL | SORT_FLAG_CASE);

        return $choices + $names;
    }

    /**
     * Auswahl der Sortierungen für Formulare.
     *
     * @return array<string, string>
     */
    public static function sortChoices(string $noneLabel = ''): array
    {
        return [
            self::SORT_NONE => '' !== $noneLabel ? $noneLabel : rex_i18n::rawMsg('mediaplace_sort_none'),
            self::SORT_DATE_DESC => rex_i18n::rawMsg('mediaplace_sort_date_desc'),
            self::SORT_DATE_ASC => rex_i18n::rawMsg('mediaplace_sort_date_asc'),
            self::SORT_TITLE_ASC => rex_i18n::rawMsg('mediaplace_sort_title_asc'),
            self::SORT_TITLE_DESC => rex_i18n::rawMsg('mediaplace_sort_title_desc'),
        ];
    }

    /** Name einer Sammlung oder null, wenn es sie nicht mehr gibt */
    public static function name(int|string $id): ?string
    {
        $tagName = self::rows()[self::resolve($id)] ?? null;

        return null === $tagName ? null : self::label($tagName);
    }

    /**
     * Vorhandene Dateien einer Sammlung, sortiert (ohne Angabe nach Titel).
     *
     * @param list<string> $types 'image', 'video' oder Dateiendungen; leer = alle
     * @return list<string>
     */
    public static function files(int|string $id, string $sort = self::SORT_NONE, array $types = ['image', 'video']): array
    {
        $tagName = self::isAvailable() ? (self::rows()[self::resolve($id)] ?? null) : null;
        if (null === $tagName) {
            return [];
        }
        $files = array_column(rex_sql::factory()->getArray(
            'SELECT DISTINCT filename FROM ' . rex::getTable('mediaplace_media_tags') . ' WHERE tag_name = ?',
            [$tagName],
        ), 'filename');

        return self::sort(self::filter(array_map('strval', $files), $types), self::SORT_NONE === $sort ? self::SORT_TITLE_ASC : $sort);
    }

    /**
     * Dateien sortieren. Titel: ohne Titel zählt der Dateiname; gleiche Werte nach Dateiname. Unbekannte Sortierung = unverändert.
     *
     * @param list<string> $files
     * @return list<string>
     */
    public static function sort(array $files, string $sort): array
    {
        $files = array_values($files);
        if (!in_array($sort, [self::SORT_DATE_ASC, self::SORT_DATE_DESC, self::SORT_TITLE_ASC, self::SORT_TITLE_DESC], true)) {
            return $files;
        }
        $byDate = self::SORT_DATE_ASC === $sort || self::SORT_DATE_DESC === $sort;
        $factor = self::SORT_DATE_DESC === $sort || self::SORT_TITLE_DESC === $sort ? -1 : 1;

        $keys = [];
        foreach ($files as $file) {
            $media = rex_media::get($file);
            $keys[$file] = $byDate ? (int) $media?->getCreateDate() : self::titleKey($file, $media);
        }
        usort($files, static function (string $a, string $b) use ($keys, $byDate, $factor): int {
            $order = $byDate ? $keys[$a] <=> $keys[$b] : self::compare((string) $keys[$a], (string) $keys[$b]);

            return 0 !== $order ? $factor * $order : self::compare($a, $b);
        });

        return $files;
    }

    /**
     * @param list<string> $files
     * @param list<string> $types
     * @return list<string>
     */
    private static function filter(array $files, array $types): array
    {
        $extensions = [];
        foreach ($types as $type) {
            array_push($extensions, ...match ($type) {
                'image' => self::IMAGE,
                'video' => self::VIDEO,
                default => [strtolower($type)],
            });
        }

        return array_values(array_filter($files, static fn (string $file): bool => null !== rex_media::get($file)
            && ([] === $extensions || in_array(strtolower(pathinfo($file, PATHINFO_EXTENSION)), $extensions, true))));
    }

    private static function titleKey(string $file, ?rex_media $media): string
    {
        $title = trim((string) $media?->getTitle());

        return '' !== $title ? $title : $file;
    }

    /** Natürliche Reihenfolge: Bild 2 vor Bild 10, Umlaute richtig einsortiert */
    private static function compare(string $a, string $b): int
    {
        static $collator = null;
        if (null === $collator) {
            $collator = class_exists(Collator::class) ? new Collator('de_DE') : false;
            if ($collator instanceof Collator) {
                $collator->setAttribute(Collator::NUMERIC_COLLATION, Collator::ON);
            }
        }
        if ($collator instanceof Collator) {
            $order = $collator->compare($a, $b);
            if (is_int($order)) {
                return $order;
            }
        }

        return strnatcasecmp($a, $b);
    }

    /** @return array<int, string> Id => Tag-Name mit Präfix */
    private static function rows(): array
    {
        static $rows = [];
        $key = (string) rex::getTable('mediaplace_tags');
        if (!isset($rows[$key])) {
            $rows[$key] = [];
            foreach (rex_sql::factory()->getArray('SELECT id, name FROM ' . $key . ' WHERE name LIKE ?', [SystemTagManager::COLLECTION_PREFIX . '%']) as $row) {
                $rows[$key][(int) $row['id']] = (string) $row['name'];
            }
        }

        return $rows[$key];
    }

    /** Zusammengelegte Sammlungen: alte Id auf die Ziel-Sammlung umleiten */
    private static function resolve(int|string $id): int
    {
        $id = (int) $id;
        $aliases = (array) rex_config::get('mediaplace', 'collection_aliases', []);
        for ($i = 0; $i < 10 && isset($aliases[$id]); ++$i) {
            $id = (int) $aliases[$id];
        }

        return $id;
    }

    private static function label(string $tagName): string
    {
        return trim(mb_substr($tagName, mb_strlen(SystemTagManager::COLLECTION_PREFIX)));
    }
}
