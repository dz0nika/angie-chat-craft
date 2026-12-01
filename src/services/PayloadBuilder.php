<?php

namespace Dz0nika\AngieChatCraft\services;

use Craft;
use Dz0nika\AngieChatCraft\AngieChat;
use craft\base\Component;
use craft\base\Element;
use craft\base\NestedElementInterface;
use craft\commerce\elements\Product;
use craft\commerce\elements\Variant;
use craft\elements\Asset;
use craft\elements\Category;
use craft\elements\Entry;
use craft\elements\Tag;
use craft\fields\data\SingleOptionFieldData;
use Dz0nika\AngieChatCraft\jobs\HeartbeatJob;
use craft\fields\Matrix;
use craft\fields\Assets as AssetsField;
use craft\fields\PlainText;
use craft\fields\Entries as EntriesField;
use craft\elements\db\ElementQueryInterface;
use craft\elements\ElementCollection;
use craft\helpers\MoneyHelper;
use craft\helpers\UrlHelper;
use Money\Money;

/**
 * Payload Builder - Extracts and cleans content from Craft entries.
 *
 * This is the most complex part of the plugin. It handles:
 * - Stripping HTML from rich text fields
 * - Flattening Matrix/nested entry blocks into readable text
 * - Extracting primary image URLs
 * - Building clean payloads for the AI engine
 *
 * The goal is to produce a single, clean string of text that the LLM
 * can understand without any Twig markup or HTML artifacts.
 */
class PayloadBuilder extends Component
{
    /** Nesting levels of blocks-in-blocks to read (page builders nest 2-3 deep). */
    private const MAX_DEPTH = 4;

    /**
     * Build a complete payload from a Craft Entry.
     */
    public function buildFromEntry(Entry $entry): array
    {
        $section = $entry->getSection();
        $entryType = $entry->getType();

        $content = $this->extractContent($entry);
        $imageUrl = $this->extractPrimaryImage($entry);

        return [
            'entry_id' => $entry->id ?? 0,
            'entry_uid' => $entry->uid ?? '',
            'site_id' => $entry->siteId ?? 1,
            // Two-letter site language, so answers use the shopper's language version.
            'language' => substr((string) $entry->getSite()->language, 0, 2),
            'title' => $entry->title ?? '',
            'url' => $entry->getUrl() ?? '',
            'content' => $content,
            'image_url' => $imageUrl,
            'section' => $section?->handle ?? 'unknown',
            'type' => $entryType?->handle ?? 'default',
            'updated_at' => $entry->dateUpdated?->format('c') ?? (new \DateTime())->format('c'),
        ];
    }

    /**
     * Build a payload from a Craft Commerce product: its own fields plus one
     * line per variant with price, sale price and availability.
     */
    public function buildFromProduct(Product $product): array
    {
        $content = trim($this->extractContent($product) . "\n\n" . $this->describeVariants($product));

        return [
            'entry_id' => $product->id ?? 0,
            'entry_uid' => $product->uid ?? '',
            'site_id' => $product->siteId ?? 1,
            // Two-letter site language, so answers use the shopper's language version.
            'language' => substr((string) $product->getSite()->language, 0, 2),
            'title' => $product->title ?? '',
            'url' => $product->getUrl() ?? '',
            'content' => $content,
            'image_url' => $this->extractPrimaryImage($product),
            'section' => 'products',
            'type' => $product->getType()->handle,
            // For the "add to cart" button on the chat's product cards.
            'variants' => $this->variantList($product),
            'categories' => $this->categories($product),
            'size_guides' => $this->sizeGuides($product),
            // Stock and catalog prices change without a product save, so the
            // backend must never dedupe a product re-sync as "unchanged".
            'updated_at' => (new \DateTime())->format('c'),
        ];
    }

    /**
     * The variants a shopper can pick on the chat's product card.
     *
     * @return list<array{id: int, title: string, price: string, on_sale: bool, in_stock: bool}>
     */
    private function variantList(Product $product): array
    {
        $variants = [];

        foreach ($product->getVariants() as $variant) {
            try {
                $amount = $variant->getSalePrice();
                $variants[] = [
                    'id' => (int) $variant->id,
                    'title' => (string) $variant->title,
                    'price' => $amount === null ? '' : Craft::$app->getFormatter()->asCurrency($amount, $variant->getStore()->getCurrency()?->getCode()),
                    'on_sale' => $variant->getPromotionalPrice() !== null,
                    'in_stock' => $variant->hasStock() && $variant->getIsAvailable(),
                    'options' => $this->options($variant),
                ];
            } catch (\Throwable $e) {
                // One broken variant must not drop the others
                continue;
            }
        }

        return array_slice($variants, 0, 100);
    }

    /**
     * Names of the product's categories and tags, for exact filtering ("for
     * women", "coats"). Entries count when the field's name says so.
     *
     * @return list<string>
     */
    private function categories(Product $product): array
    {
        $names = [];
        foreach ($product->getFieldLayout()?->getCustomFields() ?? [] as $field) {
            if (in_array($field->handle, $this->skippedFields(), true)) {
                continue;
            }
            try {
                foreach ($this->relatedTitles($field, $product->getFieldValue($field->handle)) as $title) {
                    $names[] = mb_substr($title, 0, 120);
                }
            } catch (\Throwable) {
                continue;
            }
        }

        return array_slice(array_values(array_unique($names)), 0, 30);
    }

    /** Says "size guide" in a field, volume, folder or file name. */
    private const SIZE_GUIDE = '~size[\s_-]?(guide|chart)|sizing[\s_-]?(guide|chart)|(guide|charte|tableau)s?[\s_-]?(des?[\s_-]?)?(taille|grandeur|pointure)|guia[\s_-]?de[\s_-]?tallas|gr(ö|oe)(ß|ss)en(tabelle|guide)~iu';

    /**
     * Pictures of the product's size guides: its own, or one kept on a
     * related entry or category. The backend reads each picture once, and the
     * assistant uses it only after a person confirmed what was read.
     *
     * @return list<string>
     */
    private function sizeGuides(Product $product): array
    {
        $urls = [];
        foreach (array_filter([$product, $product->getDefaultVariant()]) as $element) {
            $urls = array_merge($urls, $this->sizeGuidesOn($element));
            foreach ($element->getFieldLayout()?->getCustomFields() ?? [] as $field) {
                try {
                    $value = $element->getFieldValue($field->handle);
                    if ($field instanceof AssetsField || (! $value instanceof ElementQueryInterface && ! $value instanceof ElementCollection)) {
                        continue;
                    }
                    foreach ($value instanceof ElementQueryInterface ? (clone $value)->limit(20)->all() : $value->all() as $related) {
                        if ($related instanceof Entry || $related instanceof Category) {
                            $urls = array_merge($urls, $this->sizeGuidesOn($related, "{$field->handle} {$field->name} {$related->title}"));
                        }
                    }
                } catch (\Throwable) {
                    continue;
                }
            }
        }

        return array_slice(array_values(array_unique($urls)), 0, 3);
    }

    /** @return list<string> */
    private function sizeGuidesOn(Element $element, string $hint = ''): array
    {
        $urls = [];
        foreach ($element->getFieldLayout()?->getCustomFields() ?? [] as $field) {
            if (! $field instanceof AssetsField) {
                continue;
            }
            try {
                $value = $element->getFieldValue($field->handle);
                foreach ($value instanceof ElementQueryInterface ? (clone $value)->kind('image')->limit(10)->all() : $value as $asset) {
                    if (! $asset instanceof Asset || $asset->kind !== Asset::KIND_IMAGE) {
                        continue;
                    }
                    $name = "{$hint} {$field->handle} {$field->name} {$asset->getVolume()->handle} {$asset->getPath()}";
                    if (preg_match(self::SIZE_GUIDE, $name) && ($url = $asset->getUrl())) {
                        $urls[] = UrlHelper::isFullUrl($url) ? $url : UrlHelper::siteUrl($url);
                    }
                }
            } catch (\Throwable) {
                continue;
            }
        }

        return $urls;
    }

    /**
     * A variant's own short fields: size, colour, material.
     *
     * @return array<string, string>
     */
    private function options(Variant $variant): array
    {
        $options = [];
        foreach ($variant->getFieldLayout()?->getCustomFields() ?? [] as $field) {
            if (count($options) === 8 || in_array($field->handle, $this->skippedFields(), true)) {
                continue;
            }
            try {
                $value = $variant->getFieldValue($field->handle);
                $text = match (true) {
                    $value instanceof SingleOptionFieldData => (string) ($value->value === null || $value->value === '' ? '' : $value->label),
                    is_string($value) => trim(strip_tags($value)),
                    is_int($value), is_float($value) => (string) $value,
                    default => implode(', ', $this->relatedTitles($field, $value, true)),
                };
                if ($text !== '' && mb_strlen($text) <= 80) {
                    $options[mb_substr((string) $field->name, 0, 60)] = $text;
                }
            } catch (\Throwable) {
                continue;
            }
        }

        return $options;
    }

    /** @return list<string> */
    private function relatedTitles($field, $value, bool $anyEntry = false): array
    {
        if (! $value instanceof ElementQueryInterface && ! $value instanceof ElementCollection) {
            return [];
        }
        $elements = $value instanceof ElementQueryInterface ? (clone $value)->limit(20)->all() : $value->all();
        $named = $anyEntry || preg_match('/categor|type|genre|gender|collection|tag|colou?r|couleur|taille|size/i', $field->handle . ' ' . $field->name);

        return array_values(array_filter(array_map(fn ($element) => match (true) {
            $element instanceof Category, $element instanceof Tag => (string) $element->title,
            $named && $element instanceof Entry && $element->getOwnerId() === null => (string) $element->title,
            default => '',
        }, $elements)));
    }

    /** Fields the backend said to leave out (HeartbeatJob). */
    private function skippedFields(): array
    {
        return $this->skipped ??= (array) (Craft::$app->getCache()->get(HeartbeatJob::SKIP_FIELDS) ?: []);
    }

    private ?array $skipped = null;

    private function describeVariants(Product $product): string
    {
        $lines = [];

        foreach ($product->getVariants() as $variant) {
            try {
                $currency = $variant->getStore()->getCurrency()?->getCode();
                $money = fn (?float $amount) => $amount === null
                    ? ''
                    : Craft::$app->getFormatter()->asCurrency($amount, $currency);

                $price = $money($variant->getSalePrice());
                if ($variant->getPromotionalPrice() !== null) {
                    $price .= ' (on sale, regular price ' . $money($variant->getPrice()) . ')';
                }

                $availability = match (true) {
                    ! $variant->hasStock() => 'out of stock',
                    $variant->getIsAvailable() => 'in stock',
                    default => 'not available for purchase',
                };

                $sku = $variant->getSkuAsText();

                $lines[] = '- ' . implode(' | ', array_filter([
                    $variant->title,
                    $sku !== '' ? "SKU {$sku}" : '',
                    $price,
                    $availability,
                ]));
            } catch (\Throwable $e) {
                // One broken variant must not drop the whole product
                continue;
            }
        }

        return $lines === [] ? '' : "Variants (name | SKU | price | availability):\n" . implode("\n", $lines);
    }

    /**
     * Extract all text content from an entry's fields.
     */
    public function extractContent(Element $entry): string
    {
        $parts = [];

        if ($entry->title) {
            $parts[] = $entry->title;
        }

        $fieldLayout = $entry->getFieldLayout();
        if (! $fieldLayout) {
            return implode("\n\n", $parts);
        }

        foreach ($fieldLayout->getCustomFields() as $field) {
            if (in_array($field->handle, $this->skippedFields(), true)) {
                continue;
            }

            $value = $entry->getFieldValue($field->handle);

            if ($value === null) {
                continue;
            }

            $extracted = $this->extractFieldValue($field, $value);

            if (! empty($extracted)) {
                $parts[] = $extracted;
            }
        }

        $content = implode("\n\n", array_filter($parts));

        return $this->cleanText($content);
    }

    /**
     * Extract value from a specific field type.
     */
    private function extractFieldValue($field, $value, int $depth = 0): string
    {
        try {
            if ($field instanceof AssetsField) {
                return '';
            }

            if ($field instanceof Matrix) {
                return $this->extractMatrixContent($value, $depth);
            }

            if ($field instanceof EntriesField) {
                return $this->extractRelatedEntries($value);
            }

            if ($field instanceof PlainText) {
                return (string) $value;
            }

            // Categories, tags, nested blocks of page builders (Neo, Super
            // Table, Matrix inside Matrix...): their content or titles. Cast
            // to string, a query only gives its class name.
            if ($value instanceof ElementQueryInterface || $value instanceof ElementCollection) {
                return $this->extractElements($field->name, $value, $depth);
            }

            if (is_bool($value)) {
                return '';
            }

            // Number fields: a bare number means nothing without its label.
            if (is_int($value) || is_float($value)) {
                return "{$field->name}: {$value}";
            }

            if ($value instanceof Money) {
                return "{$field->name}: ".MoneyHelper::toString($value);
            }

            if (is_string($value)) {
                return $this->stripHtml($value);
            }

            if (is_object($value) && method_exists($value, '__toString')) {
                return $this->stripHtml((string) $value);
            }

            if (is_array($value)) {
                return $this->extractFromArray($value);
            }

            return '';
        } catch (\Throwable $e) {
            // Never crash on field extraction (third-party field types too)
            return '';
        }
    }

    /**
     * Extract content from Matrix fields (Craft 5 nested entries).
     */
    private function extractMatrixContent($matrixQuery, int $depth = 0): string
    {
        if (! $matrixQuery || $depth >= self::MAX_DEPTH) {
            return '';
        }

        $parts = [];

        try {
            // Handle ElementQuery objects safely
            if (is_object($matrixQuery) && method_exists($matrixQuery, 'all')) {
                $entries = $matrixQuery->all();
            } elseif (is_iterable($matrixQuery)) {
                $entries = $matrixQuery;
            } else {
                return '';
            }

            foreach ($entries as $block) {
                if (! $block instanceof Element) {
                    continue;
                }

                $blockContent = $this->extractBlockContent($block, $depth + 1);

                if (! empty($blockContent)) {
                    $parts[] = $blockContent;
                }
            }
        } catch (\Exception $e) {
            // Silently fail on Matrix extraction errors
            return '';
        }

        return implode("\n\n", $parts);
    }

    /**
     * Extract content from a single Matrix block (nested entry), or a block
     * of another page builder. Same rules as top-level fields, one level down.
     */
    private function extractBlockContent(Element $block, int $depth): string
    {
        $parts = [];

        $fieldLayout = $block->getFieldLayout();
        if (! $fieldLayout) {
            return '';
        }

        foreach ($fieldLayout->getCustomFields() as $field) {
            if (in_array($field->handle, $this->skippedFields(), true)) {
                continue;
            }

            $value = $block->getFieldValue($field->handle);

            if ($value === null) {
                continue;
            }

            $extracted = trim($this->extractFieldValue($field, $value, $depth));
            if ($extracted !== '') {
                $parts[] = $extracted;
            }
        }

        return implode("\n", $parts);
    }

    /**
     * Elements in a relation or nested field: nested blocks contribute their
     * content, everything else (categories, tags, users) its title.
     */
    private function extractElements(string $label, $value, int $depth): string
    {
        if ($depth >= self::MAX_DEPTH) {
            return '';
        }

        $elements = $value instanceof ElementQueryInterface
            ? (clone $value)->limit(50)->all()
            : $value->all();

        $titles = [];
        $blocks = [];

        foreach ($elements as $element) {
            if (! $element instanceof Element || $element instanceof Asset) {
                continue;
            }

            // Only blocks owned by this element are read in full; related
            // elements (users, categories, other entries) give just a title,
            // so nobody's profile fields end up in the AI index.
            if ($element instanceof NestedElementInterface && $element->getOwnerId() !== null) {
                $content = $this->extractBlockContent($element, $depth + 1);
                if ($content !== '') {
                    $blocks[] = $content;
                }
            } elseif ($element::hasTitles() && $element->title) {
                $titles[] = $element->title;
            }
        }

        return trim(implode("\n", array_filter([
            $titles !== [] ? "{$label}: ".implode(', ', $titles) : '',
            ...$blocks,
        ])));
    }

    /**
     * Extract titles from related entries.
     */
    private function extractRelatedEntries($entriesQuery): string
    {
        if (! $entriesQuery) {
            return '';
        }

        $titles = [];

        try {
            // Handle ElementQuery objects safely
            if (is_object($entriesQuery) && method_exists($entriesQuery, 'all')) {
                $entries = $entriesQuery->all();
            } elseif (is_iterable($entriesQuery)) {
                $entries = $entriesQuery;
            } else {
                return '';
            }

            foreach ($entries as $entry) {
                if ($entry instanceof Entry && $entry->title) {
                    $titles[] = $entry->title;
                }
            }
        } catch (\Exception $e) {
            // Silently fail on related entries extraction
            return '';
        }

        if (empty($titles)) {
            return '';
        }

        return 'Related: '.implode(', ', $titles);
    }

    /**
     * Extract text from array values.
     */
    private function extractFromArray(array $values): string
    {
        $parts = [];

        foreach ($values as $value) {
            if (is_string($value)) {
                $parts[] = $this->stripHtml($value);
            } elseif (is_array($value)) {
                $parts[] = $this->extractFromArray($value);
            }
        }

        return implode(' ', array_filter($parts));
    }

    /** Not a product photo: size charts, logos, downloads (field handle, folder or file name). */
    private const NOT_A_PHOTO = '/size|guide|chart|taille|logo|icon|badge|pdf|doc|file|download|video/i';

    /**
     * The product or entry photo shown on chat product cards, found
     * automatically: common photo handles first, then any Assets field;
     * images only, skipping size charts, logos and downloads by field,
     * folder or file name. Products without one use their default variant,
     * then images inside their blocks (Matrix). The optional Image Field
     * setting overrides the detection.
     */
    public function extractPrimaryImage(Element $element): ?string
    {
        $chosen = AngieChat::getInstance()?->getSettings()->imageField;
        $candidates = [$element];
        if ($element instanceof Product && ($variant = $element->getDefaultVariant())) {
            $candidates[] = $variant;
        }

        foreach ($candidates as $candidate) {
            if ($chosen && ($url = $this->imageIn($candidate, $chosen, false))) {
                return $url;
            }
        }
        foreach ($candidates as $candidate) {
            if ($url = $this->imageFrom($candidate)) {
                return $url;
            }
        }
        foreach ($candidates as $candidate) {
            foreach ($this->nestedEntries($candidate) as $block) {
                if ($url = $this->imageFrom($block)) {
                    return $url;
                }
            }
        }

        return null;
    }

    private function imageFrom(Element $element): ?string
    {
        $handles = [
            'featuredImage', 'image', 'images', 'productImage', 'productImages', 'productPhotos',
            'photo', 'photos', 'gallery', 'mainImage', 'heroImage', 'coverImage', 'thumbnail', 'picture', 'pictures',
        ];
        foreach ($element->getFieldLayout()?->getCustomFields() ?? [] as $field) {
            if ($field instanceof AssetsField) {
                $handles[] = $field->handle;
            }
        }

        foreach (array_unique($handles) as $handle) {
            if (! preg_match(self::NOT_A_PHOTO, $handle) && ($url = $this->imageIn($element, $handle, true))) {
                return $url;
            }
        }

        return null;
    }

    /** First image in an Assets field; $filter skips size charts and logos by folder or file name. */
    private function imageIn(Element $element, string $handle, bool $filter): ?string
    {
        if (! $element->getFieldLayout()?->getFieldByHandle($handle) instanceof AssetsField) {
            return null;
        }

        try {
            $value = $element->getFieldValue($handle);
            $assets = $value instanceof ElementQueryInterface ? (clone $value)->kind('image')->limit(10)->all() : $value;
            foreach ($assets as $asset) {
                if ($asset instanceof Asset && $asset->kind === Asset::KIND_IMAGE
                    && ! ($filter && preg_match(self::NOT_A_PHOTO, (string) $asset->getPath()))
                    && ($url = $asset->getUrl())) {
                    return $url;
                }
            }
        } catch (\Throwable) {
        }

        return null;
    }

    /** @return Element[] Entries inside the element's Matrix fields (one level). */
    private function nestedEntries(Element $element): array
    {
        $blocks = [];
        foreach ($element->getFieldLayout()?->getCustomFields() ?? [] as $field) {
            if (! $field instanceof Matrix) {
                continue;
            }
            try {
                $value = $element->getFieldValue($field->handle);
                foreach ($value instanceof ElementQueryInterface ? (clone $value)->limit(20)->all() : $value as $block) {
                    if ($block instanceof Element) {
                        $blocks[] = $block;
                    }
                }
            } catch (\Throwable) {
            }
        }

        return $blocks;
    }

    /**
     * Strip HTML tags and decode entities.
     * Also strips Twig syntax to avoid leaking backend code into Pinecone vectors.
     */
    private function stripHtml(string $html): string
    {
        $text = $this->stripTwig($html);

        $text = preg_replace('/<script\b[^>]*>(.*?)<\/script>/is', '', $text);
        $text = preg_replace('/<style\b[^>]*>(.*?)<\/style>/is', '', $text);

        $text = preg_replace('/<br\s*\/?>/i', "\n", $text);
        $text = preg_replace('/<\/p>/i', "\n\n", $text);
        $text = preg_replace('/<\/?(h[1-6]|div|li|tr)[^>]*>/i', "\n", $text);

        $text = strip_tags($text);

        $text = html_entity_decode($text, ENT_QUOTES | ENT_HTML5, 'UTF-8');

        return $text;
    }

    /**
     * Strip Twig template syntax before HTML stripping.
     * Prevents {% block %}, {{ variable }}, {# comments #} from leaking into vectors.
     */
    private function stripTwig(string $text): string
    {
        $text = preg_replace('/{%.*?%}/s', '', $text);
        $text = preg_replace('/{{.*?}}/s', '', $text);
        $text = preg_replace('/{#.*?#}/s', '', $text);

        return $text;
    }

    /**
     * Clean and normalize text content.
     */
    private function cleanText(string $text): string
    {
        $text = preg_replace('/[\x00-\x08\x0B\x0C\x0E-\x1F\x7F]/u', '', $text);

        $text = preg_replace('/[ \t]+/', ' ', $text);

        $text = preg_replace('/\n{3,}/', "\n\n", $text);

        // Trim each line, but keep the line breaks: removing them glued
        // words together ("Bottesdefault-bg").
        $text = preg_replace('/^[ \t]+|[ \t]+$/m', '', $text);

        return trim($text);
    }
}
