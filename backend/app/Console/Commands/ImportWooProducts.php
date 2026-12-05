<?php

namespace App\Console\Commands;

use App\Models\Book;
use App\Models\BookFormat;
use App\Models\Category;
use App\Support\Digits;
use Illuminate\Console\Command;
use Illuminate\Database\ConnectionInterface;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

/**
 * Imports the website's published WooCommerce products as books with a print format linked by
 * wc_product_id (books.wc_product_id and book_formats.wc_product_id). Safe to run again: it updates.
 * Reads the 'wordpress' connection directly: wp_posts, wp_postmeta, terms (product_cat, product_tag, pa_*).
 *
 * Digital editions come from the website's BookFix plugin (product meta _bookfix_app_{audio,pdf,summary}_price
 * and _enabled): audio → audio, pdf → ebook, summary → summary. Only their price and on/off state are imported;
 * the content is uploaded in the admin panel, and until then the app shows the edition as «به‌زودی».
 * A book whose product is no longer published (or no longer a simple product) is hidden; it comes back when the
 * product does. Runs every 10 minutes from cron, and for single products when the website reports a change
 * (POST /api/v1/hooks/products → --product=…).
 */
class ImportWooProducts extends Command
{
    protected $signature = 'hk:import-woo
        {--product=* : only these WooCommerce product ids (comma-separated too); one no longer in the shop hides its book}
        {--limit= : import at most this many products}
        {--dry-run : show what would change, write nothing}';

    protected $description = 'Import WooCommerce products (print books) from the website database';

    /** pa_* attribute taxonomy → book column */
    private const ATTRIBUTES = [
        'pa_book-author' => 'author',
        'pa_author' => 'author',
        'pa_translator' => 'translator',
        'pa_narrator' => 'narrator',
        'pa_publisher' => 'publisher',
        'pa_isbn' => 'isbn',
        'pa_page-number' => 'pages',
        'pa_shamsi-date' => 'year',
        'pa_date' => 'year', // Gregorian year, only when there is no Persian one
    ];

    private const META = ['_price', '_regular_price', '_sale_price', '_stock', '_manage_stock', '_stock_status', '_thumbnail_id', 'total_sales'];

    /** BookFix edition → app format type */
    private const BOOKFIX = ['audio' => 'audio', 'pdf' => 'ebook', 'summary' => 'summary'];

    /** format line shown under the edition in the app, for editions the importer creates */
    private const EDITION_META = ['ebook' => 'PDF', 'audio' => null, 'summary' => null];

    /** Shop-wide collections rather than subjects ("all books", "best sellers"): a book's category only when it has no other. */
    private const COLLECTION = '/^(همه|all\b|uncategor)|پرفروش|best.?sell/iu';

    public function handle(): int
    {
        $db = DB::connection(config('hyperketab.wordpress.connection'));
        $p = config('hyperketab.wordpress.prefix');
        $dry = (bool) $this->option('dry-run');
        $limit = $this->option('limit') !== null ? max(0, (int) $this->option('limit')) : null;
        $only = collect($this->option('product'))->flatMap(fn ($v) => explode(',', (string) $v))
            ->map(fn ($v) => (int) trim($v))->filter(fn ($v) => $v > 0)->unique()->values();

        $query = $db->table($p.'posts')->where('post_type', 'product')->where('post_status', 'publish')->orderBy('ID')
            ->select(['ID', 'post_title', 'post_name', 'post_content', 'post_excerpt', 'post_date_gmt']);
        if ($only->isNotEmpty()) {
            $query->whereIn('ID', $only->all());
        } elseif ($limit !== null) {
            $query->limit($limit);
        }
        $products = $query->get();
        $stats = ['created' => 0, 'updated' => 0, 'skipped' => 0, 'hidden' => 0];
        $rows = [];
        $imported = [];

        foreach ($products->chunk(100) as $chunk) {
            $ids = $chunk->pluck('ID')->all();
            $meta = $db->table($p.'postmeta')->whereIn('post_id', $ids)->whereIn('meta_key', self::metaKeys())->get()
                ->groupBy('post_id')->map(fn ($m) => $m->pluck('meta_value', 'meta_key'));
            $thumbIds = $meta->map(fn ($m) => (int) ($m['_thumbnail_id'] ?? 0))->filter()->unique()->values()->all();
            $thumbs = $this->coverUrls($db, $p, $thumbIds);
            $terms = $this->terms($db, $p, $ids);

            foreach ($chunk as $product) {
                $data = $this->map($product, $meta->get($product->ID, collect()), $thumbs, $terms->get($product->ID, collect()));
                if ($data === null) {
                    $stats['skipped']++;
                    $rows[] = [$product->ID, Str::limit($product->post_title, 40), '—', '—', 'skipped (not a simple product)'];

                    continue;
                }
                $imported[] = (int) $product->ID;
                $exists = Book::where('wc_product_id', $product->ID)->exists();
                $stats[$exists ? 'updated' : 'created']++;
                $rows[] = [$product->ID, Str::limit($data['book']['title'], 40), number_format($data['format']['price']), self::editionsLabel($data['editions']), $exists ? 'update' : 'create'];
                if (! $dry) {
                    $this->save($product->ID, $data);
                }
            }
        }

        // products that left the shop (unpublished, trashed, deleted, no longer simple): hide their books.
        // A full run only does this when it found products, so an empty or unreachable shop hides nothing.
        $gone = match (true) {
            $only->isNotEmpty() => $only->diff($imported)->values(),
            $limit === null && $imported !== [] => Book::whereNotNull('wc_product_id')->whereNotIn('wc_product_id', $imported)->pluck('wc_product_id'),
            default => collect(),
        };
        foreach (Book::whereIn('wc_product_id', $gone->all())->where('status', 'published')->get() as $book) {
            $stats['hidden']++;
            $rows[] = [$book->wc_product_id, Str::limit($book->title, 40), '—', '—', 'hide (not in the shop)'];
            if (! $dry) {
                $book->update(['status' => 'draft', 'wc_hidden_at' => now()]);
            }
        }

        if ($this->output->isVerbose() || $dry) {
            $this->table(['WC id', 'title', 'price', 'editions', 'action'], $rows);
        }
        $this->info(($dry ? '[dry run] ' : '')."{$products->count()} products: {$stats['created']} created, {$stats['updated']} updated, {$stats['skipped']} skipped, {$stats['hidden']} hidden.");

        return self::SUCCESS;
    }

    /** @return list<string> */
    private static function metaKeys(): array
    {
        $keys = self::META;
        foreach (array_keys(self::BOOKFIX) as $edition) {
            array_push($keys, "_bookfix_app_{$edition}_enabled", "_bookfix_app_{$edition}_price", "_bookmulti_{$edition}_price");
        }

        return $keys;
    }

    /**
     * BookFix editions of a product, as BookFix itself reads them: an edition is on unless its _enabled meta says
     * otherwise (older products have none), and its price is the app price, else the plugin's older per-edition price.
     *
     * @return array<string, array{enabled: bool, price: ?int}> app format type → state
     */
    public static function editions(Collection $meta): array
    {
        $out = [];
        foreach (self::BOOKFIX as $edition => $type) {
            $flag = (string) ($meta["_bookfix_app_{$edition}_enabled"] ?? '');
            $raw = (string) ($meta["_bookfix_app_{$edition}_price"] ?? '');
            if ($raw === '') {
                $raw = (string) ($meta["_bookmulti_{$edition}_price"] ?? '');
            }
            $out[$type] = ['enabled' => $flag === '' || $flag === 'yes', 'price' => self::bookfixPrice($raw)];
        }

        return $out;
    }

    /** «1,500,000» / «۱۵۰۰۰۰» → 1500000; empty, not a number or free (0) → null */
    public static function bookfixPrice(string $raw): ?int
    {
        $raw = str_replace([',', '٬', ' '], '', Digits::latin(str_replace('٫', '.', trim($raw))));

        return is_numeric($raw) && (float) $raw >= 1 ? (int) round((float) $raw) : null;
    }

    private static function editionsLabel(array $editions): string
    {
        $parts = [];
        foreach ($editions as $type => $e) {
            if (! $e['enabled']) {
                $parts[] = "{$type} off";
            } elseif ($e['price']) {
                $parts[] = $type.' '.number_format($e['price']);
            }
        }

        return $parts ? implode(', ', $parts) : '—';
    }

    /** @return Collection<int, Collection> product id → term rows (taxonomy, name, slug, parent) */
    private function terms(ConnectionInterface $db, string $p, array $ids): Collection
    {
        return $db->table($p.'term_relationships as r')
            ->join($p.'term_taxonomy as tt', 'tt.term_taxonomy_id', '=', 'r.term_taxonomy_id')
            ->join($p.'terms as t', 't.term_id', '=', 'tt.term_id')
            ->whereIn('r.object_id', $ids)
            ->where(fn ($w) => $w->whereIn('tt.taxonomy', ['product_cat', 'product_tag', 'product_type'])->orWhere('tt.taxonomy', 'like', 'pa_%')) // pa_* attributes (only known ones are used)
            ->orderBy('r.term_order')->orderBy('t.term_id')
            ->get(['r.object_id', 'tt.taxonomy', 'tt.parent', 't.term_id', 't.name', 't.slug'])
            ->groupBy('object_id');
    }

    /**
     * Cover URL per attachment id: the site's upload path on the live domain (`_wp_attached_file`), because an
     * attachment's guid keeps the host it was first uploaded on (here a test subdomain). guid only as a fallback.
     *
     * @param  list<int>  $ids
     */
    private function coverUrls($db, string $p, array $ids): Collection
    {
        if (! $ids) {
            return collect();
        }
        $files = $db->table($p.'postmeta')->whereIn('post_id', $ids)->where('meta_key', '_wp_attached_file')->pluck('meta_value', 'post_id');
        $guids = $db->table($p.'posts')->whereIn('ID', $ids)->pluck('guid', 'ID');
        $base = rtrim((string) config('hyperketab.wordpress.url'), '/').'/wp-content/uploads/';

        return collect($ids)->mapWithKeys(fn ($id) => [$id => ! empty($files[$id])
            ? $base.implode('/', array_map('rawurlencode', explode('/', ltrim((string) $files[$id], '/'))))
            : ($guids[$id] ?? null)]);
    }

    private function map(object $product, Collection $meta, Collection $thumbs, Collection $terms): ?array
    {
        $type = $terms->firstWhere('taxonomy', 'product_type')?->name;
        if ($type !== null && $type !== 'simple') {
            return null;
        }
        $attr = fn (string $tax) => $terms->where('taxonomy', $tax)->pluck('name')->map(fn ($n) => trim(html_entity_decode($n)))->filter()->values();
        [$title, $titleAuthor] = self::cleanTitle(html_entity_decode($product->post_title));

        $book = [
            'title' => $title,
            'slug' => urldecode((string) $product->post_name) ?: 'wc-'.$product->ID,
            'description' => $this->plain($product->post_content ?: $product->post_excerpt),
            'cover_path' => isset($meta['_thumbnail_id']) ? ($thumbs[(int) $meta['_thumbnail_id']] ?? null) : null,
            'tags' => $attr('product_tag')->all(),
            'status' => 'published',
            'sales' => max(0, (int) ($meta['total_sales'] ?? 0)),
        ];
        foreach (self::ATTRIBUTES as $tax => $column) {
            $values = $attr($tax);
            if ($values->isEmpty() || ! empty($book[$column])) {
                continue;
            }
            $book[$column] = match ($column) {
                'pages' => (int) preg_replace('/\D+/', '', Digits::latin($values->first())) ?: null,
                'year' => preg_match('/\d{4}/', Digits::latin($values->first()), $m) ? (int) $m[0] : null,
                'isbn' => Str::limit(Digits::latin($values->first()), 32, ''),
                default => $values->implode('، '),
            };
        }
        if (empty($book['author']) && $titleAuthor) {
            $book['author'] = $titleAuthor;
        }

        $cats = $terms->where('taxonomy', 'product_cat')->reject(fn ($c) => in_array(urldecode($c->slug), ['uncategorized', 'بدون-دسته-بندی', 'دسته-بندی-نشده'], true));
        // most specific subject first: not a shop-wide collection, then a sub-category over a top-level one
        $cat = $cats->sortBy(fn ($c) => [preg_match(self::COLLECTION, trim(html_entity_decode($c->name)).' '.urldecode($c->slug)) ? 1 : 0, (int) $c->parent !== 0 ? 0 : 1])->first();

        $price = (int) round((float) ($meta['_price'] ?? 0));
        $regular = (int) round((float) ($meta['_regular_price'] ?? 0));
        $sale = (int) round((float) ($meta['_sale_price'] ?? 0));
        if ($price <= 0) {
            $price = $sale > 0 ? $sale : $regular;
        }
        $manage = ($meta['_manage_stock'] ?? 'no') === 'yes';
        $formatMeta = $attr('pa_ghat')->merge($attr('pa_jeld'))->implode(' · ') ?: $attr('pa_book-format')->implode(' · ');

        return [
            'book' => $book,
            'editions' => self::editions($meta),
            'category' => $cat ? ['name' => trim(html_entity_decode($cat->name)), 'slug' => urldecode($cat->slug)] : null,
            'format' => [
                'price' => max(0, $price),
                'old_price' => $regular > $price ? $regular : null,
                'stock' => $manage ? (int) ($meta['_stock'] ?? 0) : (($meta['_stock_status'] ?? 'instock') === 'outofstock' ? 0 : null),
                'meta' => $formatMeta ?: null,
                'is_active' => $price > 0,
            ],
        ];
    }

    private function save(int $wcId, array $data): void
    {
        DB::transaction(function () use ($wcId, $data) {
            $categoryId = null;
            if ($data['category']) {
                $categoryId = Category::firstOrCreate(['slug' => $data['category']['slug']], ['name' => $data['category']['name']])->id;
            }
            $book = Book::firstOrNew(['wc_product_id' => $wcId]);
            $attrs = $data['book'] + ['category_id' => $categoryId ?? $book->category_id, 'wc_hidden_at' => null];
            if ($book->exists && $book->status !== 'published' && $book->wc_hidden_at === null) {
                unset($attrs['status']); // set to draft by an admin, not by this importer: stays hidden
            }
            // the shop's total_sales already counts app orders once they reach WooCommerce; never go backwards
            $attrs['sales'] = max((int) $book->sales, $attrs['sales']);
            $taken = Book::where('slug', $attrs['slug'])->where(fn ($q) => $q->whereNull('wc_product_id')->orWhere('wc_product_id', '!=', $wcId))->exists();
            if ($taken) {
                $attrs['slug'] = Str::limit($attrs['slug'], 180, '').'-'.$wcId;
            }
            $book->fill($attrs)->save();

            BookFormat::updateOrCreate(
                ['book_id' => $book->id, 'type' => 'print'],
                $data['format'] + ['wc_product_id' => $wcId],
            );

            // BookFix editions: a price on the website sets the app's price; switched off there hides it here;
            // no price leaves the edition as it is (e.g. priced in the admin panel). Files are never touched.
            foreach ($data['editions'] as $type => $e) {
                $format = BookFormat::where('book_id', $book->id)->where('type', $type)->first();
                if ($e['enabled'] && $e['price']) {
                    $format ??= new BookFormat(['book_id' => $book->id, 'type' => $type, 'meta' => self::EDITION_META[$type]]);
                    $format->fill(['price' => $e['price'], 'is_active' => true])->save();
                } elseif (! $e['enabled'] && $format?->is_active) {
                    $format->update(['is_active' => false]);
                }
            }
        });
    }

    /**
     * Website product titles carry shop/SEO wording around the book's name:
     * «معرفی و خرید کتاب X | subtitle», «کتاب X، اثر Y», «کتاب X نوشته Y | هایپرکتاب», «کتاب X - subtitle».
     * Returns [book title, author named in the title or null]. A bare «کتاب Y» (one word after it) is left alone.
     */
    public static function cleanTitle(string $raw): array
    {
        $words = fn (string $s) => count(preg_split('/\s+/u', trim($s), -1, PREG_SPLIT_NO_EMPTY));
        $trim = fn (string $s) => preg_replace('/^[\s،,.\-_–—|]+|[\s،,.\-_–—|]+$/u', '', $s);

        $t = trim(preg_replace('/\s+/u', ' ', $raw));
        $t = preg_replace('/\s*[|\-–—]\s*هایپر[\s\x{200C}]?کتاب$/u', '', $t); // shop name at the end

        $seo = false;
        if (preg_match('/^(?:معرفی و )?(?:خرید )?کتاب (?!های?[\s\x{200C}])/u', $t, $m) && $words(mb_substr($t, mb_strlen($m[0]))) >= 2) {
            $t = mb_substr($t, mb_strlen($m[0]));
            $seo = true;
        }

        $author = null;
        // «X اثر Y» / «X، نوشته Y» / «X - اثر Y»: trusted after the «کتاب» prefix or a separator, and for a 2–6 word name
        if (preg_match('/^(.+?)(\s*[،,]|\s+[\-–—])?\s+(?:اثر|نوشته(?:\x{200C}?ی)?)\s+(.+)$/u', $t, $m) && ($seo || $m[2] !== '')) {
            $name = $trim(preg_split('/\s*[|_(\[]|\s+[\-–—]\s+/u', $m[3])[0]);
            if ($words($name) >= 2 && $words($name) <= 6) {
                [$t, $author] = [$m[1], $name];
            }
        }

        $t = $trim(preg_split('/\s*\|\s*|\s+[\-–—]\s+/u', $t)[0]); // subtitle after « | » or « - »

        return [$t !== '' ? $t : trim($raw), $author];
    }

    private function plain(?string $html): string
    {
        $text = html_entity_decode(strip_tags(preg_replace('#<(br|/p|/li|/h\d)\s*/?>#i', "\n", (string) $html)), ENT_QUOTES | ENT_HTML5);
        $text = preg_replace('/\[[^\]]+\]/', '', $text); // shortcodes

        return trim(preg_replace("/\n{3,}/", "\n\n", preg_replace('/[ \t]+/', ' ', $text)));
    }
}
