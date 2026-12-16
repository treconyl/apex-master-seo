<?php

namespace Treconyl\ApexMasterSeo\Support;

use BackedEnum;
use Closure;
use DateTimeInterface;
use DOMComment;
use DOMDocument;
use DOMElement;
use DOMNode;
use DOMProcessingInstruction;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Http\Request;
use Illuminate\Support\Str;
use UnitEnum;

class ModelSchema
{
    /** @var array<string, list<string>> */
    private static array $columnsCache = [];

    /** @var array<string, bool> */
    private static array $boolColCache = [];

    private const BLOCKED_HTML_TAGS = [
        'script', 'style', 'iframe', 'object', 'embed', 'applet', 'svg', 'math',
        'form', 'input', 'button', 'textarea', 'select', 'option',
        'meta', 'link', 'base', 'frame', 'frameset', 'template', 'noscript',
    ];

    private const URL_HTML_ATTRS = ['href', 'src', 'action', 'cite', 'poster', 'data', 'background', 'longdesc', 'usemap'];

    /** @return list<string> */
    public static function columns(Model $model): array
    {
        $conn = $model->getConnection();
        $key = ($conn->getName() ?? 'default').':'.$conn->getDatabaseName().':'.$model->getTable();

        return self::$columnsCache[$key] ??= $conn->getSchemaBuilder()->getColumnListing($model->getTable());
    }

    public static function hasColumn(Model $model, ?string $column): bool
    {
        return is_string($column) && $column !== '' && in_array($column, self::columns($model), true);
    }

    public static function isBooleanOrIntColumn(Model $model, string $column): bool
    {
        $conn = $model->getConnection();
        $key = ($conn->getName() ?? 'default').':'.$conn->getDatabaseName().':'.$model->getTable().':'.$column;
        if (array_key_exists($key, self::$boolColCache)) {
            return self::$boolColCache[$key];
        }
        try {
            $type = Str::lower((string) $conn->getSchemaBuilder()->getColumnType($model->getTable(), $column));

            return self::$boolColCache[$key] = (bool) preg_match('/^(?:bool|boolean|tinyint|smallint|int|integer|bit|int2|int4)/', $type);
        } catch (\Throwable) {
            return self::$boolColCache[$key] = false;
        }
    }

    public static function hasUniqueColumn(Model $model, string $column): bool
    {
        $schema = $model->getConnection()->getSchemaBuilder();
        if (! method_exists($schema, 'getIndexes')) {
            return false;
        }
        try {
            foreach ($schema->getIndexes($model->getTable()) as $index) {
                if (! empty($index['unique']) && ($index['columns'] ?? []) === [$column]) {
                    return true;
                }
            }
        } catch (\Throwable) {
        }

        return false;
    }

    public static function col(string $configKey, string $field): ?string
    {
        $col = config("apexseo.{$configKey}.{$field}");

        return is_string($col) && $col !== '' ? $col : null;
    }

    public static function modelInstance(string $configKey, string $label): Model
    {
        $model = self::optionalModel($configKey);
        abort_unless($model !== null, 501, "{$label} model is not configured.");

        return $model;
    }

    public static function optionalModel(string $configKey): ?Model
    {
        $class = config("apexseo.{$configKey}");

        return (is_string($class) && class_exists($class) && is_subclass_of($class, Model::class)) ? new $class : null;
    }

    public static function unwrap(mixed $value): mixed
    {
        if ($value instanceof BackedEnum) {
            return $value->value;
        }

        return $value instanceof UnitEnum ? $value->name : $value;
    }

    public static function scalarAttr(Model $model, ?string $column): mixed
    {
        return self::hasColumn($model, $column) ? self::unwrap($model->getAttribute($column)) : null;
    }

    public static function formatDate(mixed $value): mixed
    {
        return $value instanceof DateTimeInterface ? $value->format(DateTimeInterface::ATOM) : $value;
    }

    public static function queryString(Request $request, string $key): ?string
    {
        $val = $request->query($key);
        if (! is_scalar($val)) {
            return null;
        }
        $trimmed = trim((string) $val);

        return $trimmed === '' ? null : $trimmed;
    }

    public static function queryInt(Request $request, string $key, int $default, int $min, int $max): int
    {
        $raw = $request->query($key);
        $val = is_scalar($raw) && is_numeric($raw) ? (int) $raw : $default;

        return max($min, min($max, $val));
    }

    public static function isValidKey(Model $model, mixed $id): bool
    {
        if (is_int($id)) {
            return $id >= 0;
        }
        if (! is_string($id) || $id === '') {
            return false;
        }
        if ($model->getKeyType() === 'int') {
            return ctype_digit($id) && (strlen($id) < 19 || (strlen($id) === 19 && $id <= '9223372036854775807'));
        }

        return strlen($id) <= 128;
    }

    public static function findLive(Model $model, string $id): ?Model
    {
        if (! self::isValidKey($model, $id)) {
            return null;
        }
        $found = $model->newQueryWithoutScopes()->find($id);

        return $found && ! self::isTrashed($found) ? $found : null;
    }

    public static function withoutTrashed(Builder $query, Model $model): Builder
    {
        if (method_exists($model, 'getQualifiedDeletedAtColumn')) {
            return $query->whereNull($model->getQualifiedDeletedAtColumn());
        }
        if (self::hasColumn($model, 'deleted_at')) {
            return $query->whereNull($model->qualifyColumn('deleted_at'));
        }

        return $query;
    }

    public static function isTrashed(Model $model): bool
    {
        if (method_exists($model, 'trashed')) {
            return (bool) $model->trashed();
        }

        return self::hasColumn($model, 'deleted_at') && $model->getAttribute('deleted_at') !== null;
    }

    public static function softDelete(Model $model): void
    {
        if (method_exists($model, 'trashed')) {
            $model->delete();

            return;
        }
        if (self::hasColumn($model, 'deleted_at')) {
            $model->forceFill(['deleted_at' => now()])->save();

            return;
        }
        abort_unless(
            config('apexseo.allow_hard_delete', false),
            422,
            'Soft delete is not supported for this model; enable allow_hard_delete to delete permanently.'
        );
        $model->delete();
    }

    public static function fillMapped(Model $model, string $configKey, array $fields): void
    {
        foreach ($fields as $field => $value) {
            $col = self::col($configKey, $field);
            if (self::hasColumn($model, $col)) {
                $model->forceFill([$col => $value]);
            }
        }
    }

    public static function uniqueSlug(
        Model $model,
        ?string $slugCol,
        string $desired,
        string $fallback = 'item',
        mixed $ignoreKey = null,
        string $separator = '-',
        int $maxBase = 240,
    ): string {
        $fallback = Str::lower($fallback);
        $base = Str::slug($desired, $separator) ?: $fallback;
        $base = rtrim(substr($base, 0, $maxBase), $separator) ?: $fallback;

        if (! self::hasColumn($model, $slugCol)) {
            return $base;
        }

        // Without global scopes so soft-deleted rows still reserve their slug/username.
        $q = $model->newQueryWithoutScopes();
        if ($ignoreKey !== null) {
            $q->where($model->getKeyName(), '!=', $ignoreKey);
        }
        $conn = $model->getConnection();
        $wrapped = $conn->getQueryGrammar()->wrap($slugCol);
        $op = $conn->getDriverName() === 'pgsql' ? 'ILIKE' : 'LIKE';
        $prefix = self::escapeLike($base.$separator, '!').'%';

        $taken = $q->where(fn ($w) => $w->where($slugCol, $base)->orWhereRaw("{$wrapped} {$op} ? ESCAPE '!'", [$prefix]))
            ->limit(500)
            ->pluck($slugCol)
            ->map(fn ($v) => Str::lower((string) $v))
            ->all();

        if (count($taken) < 500) {
            $takenSet = array_flip($taken);
            if (! isset($takenSet[$base])) {
                return $base;
            }
            for ($n = 2; $n <= 500; $n++) {
                $cand = "{$base}{$separator}{$n}";
                if (! isset($takenSet[$cand])) {
                    return $cand;
                }
            }
        }

        for ($i = 0; $i < 5; $i++) {
            $cand = $base.$separator.Str::lower(Str::random(8));
            $check = $model->newQueryWithoutScopes()->where($slugCol, $cand);
            if ($ignoreKey !== null) {
                $check->where($model->getKeyName(), '!=', $ignoreKey);
            }
            if (! $check->exists()) {
                return $cand;
            }
        }

        return $base.$separator.Str::lower(Str::random(12));
    }

    public static function escapeLike(string $value, string $escape = '\\'): string
    {
        return str_replace([$escape, '%', '_'], [$escape.$escape, $escape.'%', $escape.'_'], $value);
    }

    // ANSI ESCAPE '!' works on SQLite, PostgreSQL, SQL Server, and MySQL (where ESCAPE '\' breaks string parsing).
    public static function whereLike(Builder $query, Model $model, array $columns, string $term): void
    {
        $cols = array_values(array_filter($columns, fn (?string $c) => self::hasColumn($model, $c)));
        if ($cols === []) {
            return;
        }
        $conn = $model->getConnection();
        $driver = $conn->getDriverName();
        $grammar = $conn->getQueryGrammar();
        $op = $driver === 'pgsql' ? 'ILIKE' : 'LIKE';
        $escaped = self::escapeLike($term, '!');
        if ($driver === 'sqlsrv') {
            $escaped = str_replace('[', '![', $escaped);
        }
        $like = '%'.$escaped.'%';

        $query->where(function ($inner) use ($cols, $grammar, $op, $like) {
            foreach ($cols as $i => $col) {
                $sql = $grammar->wrap($col)." {$op} ? ESCAPE '!'";
                $i === 0 ? $inner->whereRaw($sql, [$like]) : $inner->orWhereRaw($sql, [$like]);
            }
        });
    }

    public static function validateSafeUrl(?string $url): bool
    {
        if ($url === null || trim($url) === '') {
            return true;
        }
        if (preg_match('/[\x00-\x1F\x7F]/', $url)) {
            return false;
        }
        $trimmed = trim($url);
        if (str_starts_with($trimmed, '/')) {
            return ! str_starts_with($trimmed, '//') && ! str_starts_with($trimmed, '/\\');
        }
        if (! preg_match('#^https?://#i', $trimmed)) {
            return false;
        }
        $parsed = parse_url($trimmed);

        return is_array($parsed)
            && in_array(strtolower((string) ($parsed['scheme'] ?? '')), ['http', 'https'], true)
            && ! empty($parsed['host']);
    }

    public static function safeUrlRule(): Closure
    {
        return static function (string $attribute, mixed $value, Closure $fail): void {
            if ($value !== null && (! is_string($value) || ! self::validateSafeUrl($value))) {
                $fail("The {$attribute} must be a valid http(s) URL or relative path.");
            }
        };
    }

    /** $force ignores `sanitize_html=false` (used for unsaved preview content the host never purifies). */
    public static function sanitizeHtml(?string $html, bool $force = false): ?string
    {
        if ($html === null || $html === '' || (! $force && function_exists('config') && ! config('apexseo.sanitize_html', true))) {
            return $html;
        }

        if (! class_exists(DOMDocument::class)) {
            $clean = preg_replace('#<(script|style|iframe|object|embed|svg|math|form)\b[^>]*>.*?</\1>#is', '', $html) ?? '';
            $clean = preg_replace('#<(iframe|object|embed|meta|link|base)\b[^>]*/?>#is', '', $clean) ?? '';
            $clean = preg_replace('/\s+on[a-z]+\s*=\s*(?:"[^"]*"|\'[^\']*\'|[^\s>]+)/i', '', $clean) ?? '';

            return preg_replace('/(?:javascript|vbscript|data\s*:\s*text\/html)\s*:/i', '', $clean) ?? '';
        }

        $doc = new DOMDocument('1.0', 'UTF-8');
        $prev = libxml_use_internal_errors(true);
        $doc->loadHTML(
            '<!DOCTYPE html><html><head><meta http-equiv="Content-Type" content="text/html; charset=utf-8"></head><body>'.$html.'</body></html>',
            LIBXML_NONET | LIBXML_COMPACT
        );
        libxml_clear_errors();
        libxml_use_internal_errors($prev);

        $body = $doc->getElementsByTagName('body')->item(0);
        if (! $body) {
            return '';
        }

        self::cleanHtmlNode($body, array_flip(self::BLOCKED_HTML_TAGS));

        $out = '';
        foreach ($body->childNodes as $child) {
            $out .= $doc->saveHTML($child);
        }

        return $out;
    }

    /** @param array<string, int> $blockedTags */
    private static function cleanHtmlNode(DOMNode $node, array $blockedTags): void
    {
        for ($i = $node->childNodes->length - 1; $i >= 0; $i--) {
            $child = $node->childNodes->item($i);
            if ($child instanceof DOMComment || $child instanceof DOMProcessingInstruction) {
                $node->removeChild($child);

                continue;
            }
            if (! $child instanceof DOMElement) {
                continue;
            }
            $tag = strtolower($child->localName ?: $child->tagName);
            if (isset($blockedTags[$tag])) {
                $node->removeChild($child);

                continue;
            }
            if ($child->hasAttributes()) {
                for ($j = $child->attributes->length - 1; $j >= 0; $j--) {
                    $attr = $child->attributes->item($j);
                    $name = strtolower($attr->name);
                    $val = $attr->value;

                    if (str_starts_with($name, 'on') || in_array($name, ['srcdoc', 'formaction', 'xlink:href'], true)) {
                        $child->removeAttribute($attr->name);
                    } elseif ($name === 'style') {
                        $css = self::filterStyle($val);
                        $css === '' ? $child->removeAttribute($attr->name) : $child->setAttribute($attr->name, $css);
                    } elseif ($name === 'srcset') {
                        foreach (array_filter(array_map('trim', explode(',', $val))) as $part) {
                            $url = preg_split('/\s+/', $part)[0] ?? '';
                            if (! self::isSafeHtmlUrl($url, false)) {
                                $child->removeAttribute($attr->name);

                                break;
                            }
                        }
                    } elseif (in_array($name, self::URL_HTML_ATTRS, true) && ! self::isSafeHtmlUrl($val, $name === 'href')) {
                        $child->removeAttribute($attr->name);
                    }
                }
            }
            self::cleanHtmlNode($child, $blockedTags);
        }
    }

    private const STYLE_ALLOW = [
        'float', 'margin', 'margin-left', 'margin-right', 'margin-top', 'margin-bottom',
        'width', 'max-width', 'height', 'display', 'text-align', 'clear',
    ];

    /** Keep only allow-listed declarations; drop any with url(, expression or javascript, or CSS escapes. */
    private static function filterStyle(string $css): string
    {
        $css = preg_replace('#/\*.*?\*/#s', '', html_entity_decode($css, ENT_QUOTES | ENT_HTML5, 'UTF-8')) ?? '';
        $keep = [];
        foreach (explode(';', $css) as $decl) {
            if (! str_contains($decl, ':')) {
                continue;
            }
            [$prop, $value] = array_map('trim', explode(':', $decl, 2));
            $norm = preg_replace('/[\x00-\x20\x7F]+/', '', strtolower($value)) ?? '';
            if (! in_array(strtolower($prop), self::STYLE_ALLOW, true) || str_contains($value, '\\')
                || preg_match('/url\(|expression|javascript|vbscript|@import/', $norm)) {
                continue;
            }
            $keep[] = strtolower($prop).': '.$value;
        }

        return implode('; ', $keep);
    }

    private static function isSafeHtmlUrl(string $value, bool $allowMailTel): bool
    {
        $decoded = html_entity_decode($value, ENT_QUOTES | ENT_HTML5, 'UTF-8');
        $norm = preg_replace('/[\x00-\x20\x7F]+/', '', strtolower($decoded)) ?? '';
        if ($norm === '') {
            return true;
        }
        if (preg_match('/^([a-z][a-z0-9+.-]*):/', $norm, $m)) {
            $allowed = $allowMailTel ? ['http', 'https', 'mailto', 'tel'] : ['http', 'https'];
            if (in_array($m[1], $allowed, true)) {
                return true;
            }

            return ! $allowMailTel
                && (bool) preg_match('/^data:image\/(?:png|jpe?g|gif|webp|avif);base64,[a-z0-9+\/=]+$/i', $norm);
        }
        $beforeDelimiter = explode('/', explode('?', explode('#', $norm)[0])[0])[0];

        return ! str_contains($beforeDelimiter, ':');
    }
}
