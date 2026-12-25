# Changelog

All notable changes to this project will be documented in this file.

The format is based on [Keep a Changelog](https://keepachangelog.com/en/1.0.0/),
and this project adheres to [Semantic Versioning](https://semver.org/spec/v2.0.0.html).

## 1.2.4 - 2026-12-25

### Fixed

- bound digest and weekly stock-mail fanout with durable recipient, actor, entity, and exact-edge abuse guards before SMTP dispatch

## 1.2.3 - 2026-12-20

### Fixed

- Release packaging: bundled runtime assets (`js/vendor`, `css/vendor`, public docs) are no longer dropped from the archive; the build now fails if any runtime file is missing.
- trim summaries to app store 128-char XSD limit
- resync self-contained dropzone focus ring
- VerifyDeployedTree guard update + DI factory arity fix
- label-wrapped file-pick for catalog photo
- allow occ app:remove in UninstallRepairFlow (pack sync)
- sync license companion-device Polish copy
- add missing app-side ApiTrait contract for synced TransferApiController
- drop stale *TableCatalog import in UpgradeBackupIntegrityTest
- harden snapshot/restore deletes; test guard raises rotation clamp

### Added

- fill store descriptions + summaries to 15 locales
- localized summaries for all shipped description locales
- deployed-tree gate + license-page resync

### Changed

- resync support-us + commit lane l10n regen
- resync contract test (architecture-tolerant shell asset check)
- sync pending worktree changes
- resync config-transfer
- commit pending worktree changes
- resync app-feedback, config-transfer and support-us consumer copies
- refresh localized app metadata
- resync config-transfer hidden-input pin
- resync config-transfer disclosure affordance
- resync shared engine (apply locks released post-commit, REPLACE wipe in locked window)
- rewrite ZH-Hant app-store texts (summary/description)
- rewrite ZH app-store texts (summary/description)
- rewrite RU app-store texts (summary/description)
- rewrite TR app-store texts (summary/description)
- rewrite NB app-store texts (summary/description)
- rewrite DA app-store texts (summary/description)
- rewrite SV app-store texts (summary/description)
- rewrite PT app-store texts (summary/description)
- rewrite PL app-store texts (summary/description)
- rewrite IT app-store texts (summary/description)
- rewrite NL app-store texts (summary/description)
- rewrite ES app-store texts (summary/description)
- rewrite FR app-store texts (summary/description)
- rewrite DE+EN app-store texts (summary/description)
- register harmonization — cohort-aligned address forms, key-order sync
- re-sync pack drift (config-transfer/license-page/support-us)
- update js files

## 1.2.2 - 2026-12-17

### Fixed

- trim summaries to app store 128-char XSD limit

### Changed

- resync contract test (architecture-tolerant shell asset check)

## 1.2.1 - 2026-12-17

### Fixed

- resync self-contained dropzone focus ring
- VerifyDeployedTree guard update + DI factory arity fix
- label-wrapped file-pick for catalog photo
- allow occ app:remove in UninstallRepairFlow (pack sync)
- sync license companion-device Polish copy
- add missing app-side ApiTrait contract for synced TransferApiController
- drop stale *TableCatalog import in UpgradeBackupIntegrityTest
- harden snapshot/restore deletes; test guard raises rotation clamp
- keep 'Check Partner' brand literal in all locales
- drop dead duplicate phpQRCode copy from lib/Vendor
- neutral pan-Spanish + usted register in es catalog
- gate 'Open claim' url emit on acting-uid EXP eligibility
- nb da_DK bleed snackene -> snacksene in expense credit msgstr
- un-placebo mutation batteries (invalid phpunit flag)
- translate expense-credit keys in 14 catalogs + canonical classes
- translate credit-balance labels + widen mutation battery
- close three wedges + enforce key contract on claim route

### Added

- fill store descriptions + summaries to 15 locales
- localized summaries for all shipped description locales
- deployed-tree gate + license-page resync
- declare agentExposure none (suite MCP readiness)
- EXP claim routing via live mapping + service-level ingress

### Changed

- sync pending worktree changes
- resync config-transfer
- commit pending worktree changes
- resync app-feedback, config-transfer and support-us consumer copies
- refresh localized app metadata
- resync config-transfer hidden-input pin
- resync config-transfer disclosure affordance
- resync shared engine (apply locks released post-commit, REPLACE wipe in locked window)
- rewrite ZH-Hant app-store texts (summary/description)
- rewrite ZH app-store texts (summary/description)
- rewrite RU app-store texts (summary/description)
- rewrite TR app-store texts (summary/description)
- rewrite NB app-store texts (summary/description)
- rewrite DA app-store texts (summary/description)
- rewrite SV app-store texts (summary/description)
- rewrite PT app-store texts (summary/description)
- rewrite PL app-store texts (summary/description)
- rewrite IT app-store texts (summary/description)
- rewrite NL app-store texts (summary/description)
- rewrite ES app-store texts (summary/description)
- rewrite FR app-store texts (summary/description)
- rewrite DE+EN app-store texts (summary/description)
- register harmonization — cohort-aligned address forms, key-order sync
- re-sync pack drift (config-transfer/license-page/support-us)
- update js files
- add full AGPL-3.0 license text
- resync shared packs + l10n regeneration
- preserve pending workspace changes
- refresh store + manual captures on healed expense-gating UI

## 1.2.0 - 2026-11-24

### Added

- Expense credits ("Auslagen"): members record out-of-pocket expenses that net against the payroll deduction — web `/log` dialog, kitchen-tablet entry (live-only, manager step-up proxy), per-entry self cap, optional clamp-at-zero mode, ExpenseCheck claim routing + settlement facade contract.
- New org settings under Benefits: master toggle, member self-entry, self-entry limit, clamp mode, kiosk entry, expense routing — all classified for config transfer.
- ExpenseCheck claim routing is live: when routing + the category/cost-center mapping are configured, an expense submit creates a real ExpenseCheck draft claim (receipt line with provenance, request-key dedupe) and the success toast deep-links into the claim. Inactive or stale mappings degrade to the ledger route.
- Payroll CSV/XLSX gains `credits_cents`/`unused_credit_cents` per user and `entry_type`/`reason` columns (appended — positional parsers unaffected); My Month shows the credits row and a credit-balance label when the net is negative.
- Members get a Nextcloud notification when a manager or terminal proxy records a credit for them; Users shows a payout anomaly badge when credits exceed gross.
- XLSX payroll export gains an informational `credits_by_site` sheet; My Month shows a secondary "Record expense" quick link while the feature is enabled.

### Fixed

- Device expense proxy now requires a live unlock session AND a fresh manager step-up secret (a stolen PIN alone can no longer proxy).
- Facade `voidCredit` returns `false` when a concurrent void won the row instead of claiming a void it did not perform.
- `expense.facade_void` audit action is only emitted for actual facade voids.
- Expense claim `source_ref` is deterministic so ExpenseCheck-side dedupe survives resubmits.
- User and colleague searches now also match display names (uid-only backends).
- Concurrency hardening: concurrent claim submits collapse into exactly one ExpenseCheck draft (request-key race + unique-index re-read + settle-wait on the two-step claim write); a failed claim line can no longer orphan an empty draft (atomic compensation); a replayed key with changed payload now hard-fails `idempotency_conflict` instead of silently returning the wrong draft.
- Claim routing now requires an idempotency key like the ledger path — a key-less submit can no longer mint duplicate claims; write paths key on the stored routing so a degraded claim route hard-fails `expense_route_unavailable` rather than silently writing a ledger credit.
- Period open no longer wedges after many close/open cycles within one month (successor labels derive from the max existing suffix instead of a capped probe).
- The user rate limiter no longer answers spurious 429s when two legitimate requests from the same user arrive at the same instant (bounded lock retry).
- Translations: credit-balance statement labels translated for all 14 remaining locales (previously English fallback).

## 1.1.6 - 2026-11-13

### Fixed

- toast channel, 90 runtime strings, ≤480 sheet margin
- margin:auto on pack dialog — NC core reset uncenters top-layer dialogs
- sync config-transfer pack — schema cache, file-input specificity, sheet clip
- sync config-transfer pack — positional t() interpolation
- zh_CN canonical order + parity coverage, pt label-in-name dep
- hospitality/settings templates + shopping-list builder
- converge ensureDefaultSite to winner on snk_sites_code_uq race
- PHP_SAPI cli guards on Atlas probe scripts
- unique-index writes carry real conflict paths (unique_index_write_no_conflict_path)
- people and colleague search skip deactivated accounts

### Added

- config & data transfer — encrypted test→prod pack

### Changed

- pack re-sync — replace-confirm token width (cramped_form_controls)
- l10n: zh-Hant/zh_TW catalog + locale wiring
- l10n: add zh_CN catalog
- l10n: complete translations across the app language set
- settings/shopping-list contracts follow CSP-migrated handlers
- repair 1.1.5 section — position, format, real bullets

## 1.1.5 - 2026-11-06

### Fixed

- Deactivated Nextcloud accounts are no longer offered in people and
  colleague pickers — they can never sign in or be booked for.
- Disabled dropdown fields show their arrow again instead of looking
  like plain text inputs.
- Long navigation menu labels now wrap cleanly instead of breaking the
  menu layout.
- Concurrent snack logging is hardened against rare write races that
  could leave duplicate rows.
- Corrected several translations (Dutch state label, and texts that no
  longer matched the controls they describe).

### Changed

- Refreshed App Store screenshots from clean marketing captures.

## 1.1.4 - 2026-10-25

### Fixed

- nb/sv lexicon bleed — annullér→annuller, storna→annullera, reviewed allowlists
- armor snk-btn variant paint on <button> against NC core repaint
- media-boundary ownership, table wrap, free-item plural, screenshot-matrix
- dark-theme accent-ink token + e2e user-state reset

### Changed

- baseline-green guard — kill-test must pass unmutated
- canonical en/de regen (free-item plural + tablet seats) — shared-pack resync leftover
- assert intro substitutes %s, never literal (shared pack re-sync)
- normalize tarball modes + host-side signature audit (GH #47)
- shared e2e instance-lock harness
- Atlas farm v3.5.15: snackcheck r2 seal — dual critic ACCEPT
- add UpgradeBackupStateGuard test support; sync contract tests + l10n catalogs
- fleet sync — drop deprecated clip: rect(), eslint-clean app-feedback regex

## 1.1.3 - 2026-10-10

### Changed

- shared app-feedback render (focus-ring + toast-dedup SSOT)
- Atlas farm v3.5.14: l10n corruption sweep + aria-invalid error border + spec fixes

## 1.1.2 - 2026-10-04

### Fixed

- Dialogs now close on Escape even when another Nextcloud app suppresses the native dialog cancel event (central fix covering all app dialogs).
- Modal focus restoration hardened; form errors marked aria-invalid on reject paths.
- Localization fixes.

### Changed

- Atlas v3.5.14 verification pass: expanded contract coverage; store screenshot URLs corrected.

- Regenerate `l10n/*.js` without CSP-breaking `pluralForm` third args (shared regenerator).

### Fixed

- “Close anyway?” mistranslations (ES/DA/NL/SV/PT-BR/PL/FR) that rendered as “near/close” instead of dismiss.
- Device API `vendorPublicKeyB64` now follows `VendorPublicKey::publicKeyB64()` (lab TEST key when configured).

## 1.1.0 - 2026-09-04

### Changed
- Nextcloud **35** support (`max-version` 35). Symfony Console 7–ready command signatures verified.

## 1.0.9 - 2026-08-27

### Added

- Optional catalog item pictures (JPEG/PNG/WebP, AppData-backed) on Log tiles and Catalog.
- Log browse: category groups, instant find, category filter chips, and category icons.
- App Store: seven 1920×1040 screenshots, `SECURITY.md`, release `Makefile`, and `info.xml` listing URLs (`organization` + `tools`).

### Changed

- Log: Colleague/Company fields sit above the snack grid (quantity stays under More options).
- Integration tests deactivate temporary catalog items so kitchens stay tidy.
- Filter / mode panels aligned with Check-family recipes (filter panel, quick pills, embedded mode).

All notable changes to this project will be documented in this file.

The format is based on [Keep a Changelog](https://keepachangelog.com/en/1.0.0/),
and this project adheres to [Semantic Versioning](https://semver.org/spec/v2.0.0.html).

## 1.0.8 - 2026-08-27

### Removed

- Drop unused `snk_unlock_tokens` table (unlock sessions remain cache-only; Absolute No-Go dual-SoT hygiene).

## 1.0.7 - 2026-08-13

### Changed

- Packaging release: version bump for ready4upload / production archive (local install already at 1.0.6).

## 1.0.6 - 2026-08-13

### Changed

- Align `appinfo/version` with `info.xml` and prepare first ready4upload production archive.

