# Variation Import Guard roadmap

## WordPress.org priorities for 12 December 2026

GitHub readme stable tag **1.0.5**. [Directory snapshot](https://wordpress.org/plugins/variation-import-guard/) **1.0.4**, fewer than 10 active installations. Check the current SVN stable tag, downloadable ZIP header and walkthrough before promoting 1.0.5. A cached listing can lag a release.

Help merchants check a supplier CSV before importing it. Offer a small file they can inspect, correct and compare with the native WooCommerce importer.

### Alternatives a user might consider

| Directory listing | Documented workflow | Active installs |
| --- | --- | --- |
| [Listing](https://wordpress.org/plugins/product-import-export-for-woo/) | WebToffee imports and exports WooCommerce products and handles bulk CSV updates. | 80,000+ |
| [Listing](https://wordpress.org/plugins/woocommerce-xml-csv-product-import/) | WP All Import for WooCommerce maps supplier fields and product variations. | 20,000+ |

These are published descriptions and rounded install bands observed on the review date. They do not measure search position or comparative performance.

### Next two decisions

1. **First release check** — Publish six small fixtures including a variation-only update. Compare create and update decisions with native WooCommerce before and after 11.2. Record version and expected row outcome. Require zero unexplained blocker differences.
2. **Next milestone** — Preview moved rows, changed headings and a sample of changed cells. Compare the preview with the downloaded file. Benchmark the documented 8 MB and 15,000-row limits separately.

### Listing experiment

- **Proposed short description** — Check WooCommerce variation CSVs for missing parents, duplicate SKUs and attribute errors. Download a corrected file before import.
- **First screenshot** — Show one child above its parent, the row finding and the reordered download. Use the same SKU in the walkthrough and sample CSV.
- **FAQ to answer** — Does downloading a corrected file change my product catalog?

Record the first 20 WordPress.org results for “WooCommerce variation CSV missing parent” in the same locale each week for eight weeks. Record absence as outside the first 20. Keep the slug fixed. Compare four weeks before and after the description change, log release dates and track the public install band. Treat 10+ active installs as a planning target, not a prediction. If visibility improves without a band change, observe five first-time users attempting the pictured task before adding features.

Variation Import Guard checks a WooCommerce CSV before an import writes to the catalog. The priority is to predict how WooCommerce will interpret each variation and show exactly what the corrected file changes. The existing [competitor review](docs/competitor-review.md) remains the background for this plan.

## Release milestones

| Target | Work | Acceptance criteria | Impact / effort |
| --- | --- | --- | --- |
| 1.0.3 | Stabilize mapping, native attribute columns, encoding, temporary files, repeated submissions, and all three dashboard views. | Passing PHP matrix and WordPress Plugin Check. Verify the full upload-to-download flow on staging before publishing to WordPress.org. | High / medium |
| 1.1.0 | Add WooCommerce importer compatibility for **create** and **update existing**. Cover parent SKU and ID references, valid GTIN-only variations on supported versions, and update rows that intentionally omit existing values. | Run the same fixture files through preflight and the native importer on one supported WooCommerce version before 11.2 and one at or after 11.2. Record every difference, with zero unexplained blocker mismatches for the documented scenarios. [WooCommerce CSV importer](https://woocommerce.com/document/product-csv-importer-exporter/#add-variations-while-updating-a-variable-product) | High / medium |
| 1.1.0 | Publish small sample CSVs for valid variations, parent order, duplicate SKU, incompatible attributes, inherited stock, and a variation-only update. | Each sample has expected outcomes tested by CI. A merchant can try the full flow without using store data. [Existing parser harness](tests/preflight-tests.php) | High / low |

## Next

| Target | Work | Acceptance criteria | Impact / effort |
| --- | --- | --- | --- |
| 1.2.0 | Show a repair preview with before/after headers, a count of rows moved, and a sample of changed cells. Identify any ambiguous output mapping before download. | Report counts match actual differences in golden CSV fixtures. Explain the effect of spreadsheet-safe prefixes on SKUs and parent references. Keep preview truncation explicit. [Current download behavior](readme.txt) | High / medium |
| 1.2.0 | Make catalog checks report lookup failures and verify SKU and ID matching against a populated WooCommerce store. | Cover active and trashed products, SKU case behavior, ID matching, and varied parent types. Measure query count and duration at 1,000 and 15,000 rows. Publish the environment and timings before claiming a performance improvement. [Current catalog lookup](includes/class-csv-preflight.php) | High / medium |
| 1.3.0 | Publish a compatibility and capacity table with WordPress, PHP, WooCommerce, file size, elapsed time, and peak memory. | Include a run at the advertised 8 MB and 15,000-row limits, plus separate wide and long record cases. Keep all measurements reproducible using synthetic CSVs. [Existing release validation](docs/validation-report.md) | Medium / medium |

## Later

- Test whether repeat users need locally saved mapping presets. Prioritize the feature when at least three independent merchants request it or repeat-mapping tests show meaningful time savings. Retain field choices only and revalidate them on each file.
- Consider an optional large-file or CLI mode after profiling the full upload, parser, and database lookup on a representative WooCommerce catalog. Set a published memory and elapsed-time budget before raising limits.

## Competitive position

This is a comparison of documented workflows. Standalone preflight and repair capabilities in the products below have not been independently tested.

| Option | Published strengths | Opportunity for Variation Import Guard |
| --- | --- | --- |
| WooCommerce built-in CSV importer | Column mapping, product and variation import, create/update, import results. [Documentation](https://woocommerce.com/document/product-csv-importer-exporter/) | Match the importer's decisions before the merchant runs it and link each finding to a CSV row. |
| WebToffee Product Import Export | Free product import/export, premium variable-product workflows, documented retry of failed rows. [Listing](https://wordpress.org/plugins/product-import-export-for-woo/) · [Troubleshooting](https://www.webtoffee.com/docs/imp-exp-suite/troubleshoot-import-failures/) | Give merchants a correction preview and row report before any import writes occur. |
| WP All Import for WooCommerce | Visual mapping and multiple ways to associate parents and variations. [Listing](https://wordpress.org/plugins/woocommerce-xml-csv-product-import/) · [Variable products](https://www.wpallimport.com/documentation/import-variable-products-woocommerce/) | Preserve the simple native-importer workflow with small fixtures and clearer guidance about supported supplier inputs. |
| WooCommerce Product CSV Import Suite | Paid bulk import/export with separate variation CSVs and ID/SKU matching. [Product page](https://woocommerce.com/products/product-csv-import-suite/) | Validate a single WooCommerce CSV that contains both variable parents and their children. |
| WP Ultimate CSV Importer for WooCommerce | Companion importer for WooCommerce products, variations, and other records. [Listing](https://wordpress.org/plugins/import-woocommerce/) | Focus on explainable variation checks with a small administrative interface. |

WooCommerce support threads describe trouble linking imported variations and interpreting parent identifiers. They establish specific scenarios worth testing. Use fixture tests and support feedback to measure how often the plugin catches those problems. [Variables and variations](https://wordpress.org/support/topic/issues-importing-variables-and-their-variations/) · [Product IDs](https://wordpress.org/support/topic/product-ids-messed-up/)

## Browser quality gate (candidate, December 2026)

- Require the existing quality workflow to pass Chrome on a disposable installation with WooCommerce at supported minimum and current WordPress/PHP combinations. Test upload, mapping, repair, read-only catalog check, downloads and the native importer; intentionally invalid nonce receives 403.
- Check all three plugin screens at 320, 390, 768, 1024 and 1440 CSS pixels. Fail on overflow, serious/critical WCAG findings, uncaught JavaScript/console errors, DevTools requests that fail or return HTTP 4xx/5xx. Report warnings and navigation timing separately; preserve PHP and parser gates.
- Upload fixture-only browser trace, screenshots, diagnostic JSON and PHP logs. No production credentials or site access.
