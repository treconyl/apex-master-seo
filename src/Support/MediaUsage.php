<?php

namespace Treconyl\ApexMasterSeo\Support;

use Illuminate\Database\Eloquent\Model;
use Treconyl\ApexMasterSeo\Http\Controllers\ContentController;

/** Finds the posts, products, pages and categories whose image, gallery or body mention a library file (or any file inside a folder). */
class MediaUsage
{
    public const LIMIT = 5;

    public function __construct(private readonly MediaLibrary $lib) {}

    /** @return array{items: list<array{type: string, id: mixed, title: string}>, more: bool} up to LIMIT hits */
    public function find(string $rel, bool $dir): array
    {
        $path = $this->lib->root().'/'.$rel.($dir ? '/' : '');
        $enc = implode('/', array_map('rawurlencode', explode('/', $path)));
        // Stored as typed, URL-encoded (names with spaces) or inside a JSON column (slashes escaped as "\/").
        $needles = array_values(array_unique([$path, $enc, str_replace('/', '\\/', $path), str_replace('/', '\\/', $enc)]));

        $items = [];
        foreach ($this->sources() as [$type, $model, $title, $cols]) {
            $cols = array_values(array_filter($cols, fn (?string $c) => ModelSchema::hasColumn($model, $c)));
            if ($cols === []) {
                continue;
            }
            try {
                $conn = $model->getConnection();
                $driver = $conn->getDriverName();
                $grammar = $conn->getQueryGrammar();
                $q = ModelSchema::withoutTrashed($model->newQueryWithoutScopes(), $model);
                $q->where(function ($w) use ($cols, $needles, $driver, $grammar) {
                    foreach ($cols as $col) {
                        foreach ($needles as $n) {
                            $like = '%'.ModelSchema::escapeLike($n, '!').'%';
                            // pgsql: a json column has no LIKE, compare its text form.
                            $expr = $grammar->wrap($col).($driver === 'pgsql' ? '::text ILIKE' : ' LIKE');
                            $w->orWhereRaw("{$expr} ? ESCAPE '!'", [$like]);
                        }
                    }
                });
                $select = array_values(array_filter([$model->getKeyName(), ModelSchema::hasColumn($model, $title) ? $title : null]));
                foreach ($q->limit(self::LIMIT + 1 - count($items))->get($select) as $row) {
                    $items[] = ['type' => $type, 'id' => $row->getKey(), 'title' => (string) (ModelSchema::scalarAttr($row, $title) ?? '#'.$row->getKey())];
                }
            } catch (\Throwable) {
                // A table the connector cannot search (odd column type) must not block the owner; the other tables still count.
            }
            if (count($items) > self::LIMIT) {
                break;
            }
        }

        return ['items' => array_slice($items, 0, self::LIMIT), 'more' => count($items) > self::LIMIT];
    }

    /** @return list<array{0: string, 1: Model, 2: ?string, 3: list<?string>}> */
    private function sources(): array
    {
        $out = [];
        if ($post = ModelSchema::optionalModel('post_model')) {
            $out[] = ['post', $post, ModelSchema::col('columns', 'title'), [ModelSchema::col('columns', 'image'), ModelSchema::col('columns', 'content_html')]];
        }
        if ($cat = ModelSchema::optionalModel('category_model')) {
            $out[] = ['category', $cat, ModelSchema::col('category_columns', 'name'), [ModelSchema::col('category_columns', 'image'), ModelSchema::col('category_columns', 'content')]];
        }
        foreach (ContentController::configured() as $type => $cfg) {
            $col = function (string $field) use ($cfg): ?string {
                $cols = (array) ($cfg['columns'] ?? []);
                $v = array_key_exists($field, $cols) ? $cols[$field] : (ContentController::DEFAULT_COLUMNS[$field] ?? null);

                return is_string($v) && $v !== '' ? $v : null;
            };
            $out[] = [$type, new $cfg['model'], $col('title'), [$col('image'), $col('content_html'), $col('gallery')]];
        }

        return $out;
    }
}
