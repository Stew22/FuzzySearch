# WoodMart Fuzzy Search

Fuzzy search engine for WooCommerce with typo tolerance, phonetic matching, SKU search, and WoodMart AJAX flyout integration. Configurable via a settings wizard stored in `wp_options`.

## Features

- **Typo Tolerance** — Uses SQL `LIKE` with partial matching across product title, excerpt, and content; handles misspellings gracefully
- **Phonetic Matching** — Leverages MySQL `SOUNDS LIKE` so phonetically similar words still return results
- **SKU Search** — Joins `wp_postmeta` on `_sku` so customers can search by product SKU directly
- **Custom Meta Keys** — Extend search to additional meta fields (e.g. `rank_math_focus_keyword`) via the settings panel
- **Word Aliases** — Map search terms to canonical product names (e.g. "coke" → "cola") via a wizard-managed alias table
- **Multi-Term AND Logic** — Multiple search words are ANDed together; each alias target is ORed, so any alias match counts
- **WoodMart AJAX Flyout** — Hooks into `woodmart_ajax_search_args` so the live-search dropdown benefits from the same fuzzy logic
- **Relevance Weighting** — Custom `posts_orderby` filter pushes title matches above content matches
- **Guest + Admin Safe** — Skips processing on true admin page loads but fully active during AJAX requests

## Requirements

- WordPress 5.8+
- PHP 7.4+
- WooCommerce 6.0+
- WoodMart theme (for AJAX flyout integration; standard WP search works without it)
- MySQL 5.6+ (for `SOUNDS LIKE` support)

## Installation

1. Upload the `FuzzySearch` folder to `/wp-content/plugins/`
2. Activate via **Plugins → Installed Plugins**
3. Go to **Fuzzy Search Settings** in the WordPress admin to configure aliases and meta keys

## Configuration

### Word Aliases
Add aliases in the settings wizard. Format: `search term → target product name`.

Example:
```
coke → cola
lip balm → lip moisturiser
```

### Searchable Meta Keys
Add extra `wp_postmeta` keys to include in the search index:
```
rank_math_focus_keyword
_custom_product_tag
```

## How It Works

1. The raw search query is intercepted via `posts_search` and `request` filters
2. Any configured aliases are resolved to their canonical targets
3. For each term (original + alias targets), a `LIKE`/`SOUNDS LIKE` clause set is built
4. Multiple alias sets are combined with `OR` so any match surfaces the product
5. SKU metadata is joined via `posts_join` and included in every clause

## Author

Domonique Dantu
