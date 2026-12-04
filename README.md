# Magento 2 se-updater Companion

Companion Magento module for **se-updater**, a Rust accelerator for `bin/magento setup:upgrade`.

Keeps the normal Magento command. When a trusted `se-updater` binary is available, `bin/magento setup:upgrade` runs it: se-updater skips Magento's setup when nothing setup-relevant changed (well under a second instead of about a minute) and otherwise runs Magento's own `setup:upgrade` itself. Output and exit codes are those of the run that happened.

## What it does

- Registers `setup:upgrade` through Magento's DI `CommandList`. Symfony resolves registered commands before Magento's setup command loader, so no `<preference>` is needed and it does not interfere with other companions (such as `spmt/magento2-spmt-fast-di-compile`, which replaces the command loader).
- Forwards `--keep-generated`; `-v` adds se-updater's `--explain` decision output.
- `--standard` runs Magento's own `setup:upgrade`.
- Steps aside, so Magento's own command runs unchanged, when:
  - `SE_UPDATER_NATIVE=1` is set. se-updater sets it on its own native fallback, which prevents loops. You can set it too.
  - no trusted binary is found;
  - you pass an option only Magento implements: `--safe-mode`, `--data-restore`, `--convert-old-scripts`, `--dry-run`, `--magento-init-params`, ...
- No timeout: a native fallback takes as long as Magento needs.

## Binary

Looked up in this order:

1. `vendor/spmt/magento2-spmt-se-updater/bin/se-updater`
2. `rust/se-updater/target/release/se-updater` (local build)

A binary is trusted only if:

- its real path is inside the Magento root (symlinks inside the root, such as a Composer path repository, are fine);
- it is owned by the current user or root;
- nothing from the root down to it is world-writable;
- group-writable paths are accepted only when the Magento root itself is group-writable, so the binary is never easier to replace than the PHP code `bin/magento` already runs.

There are no release binaries yet; build one with `cargo build --release` in `rust/se-updater`.

## Install

```bash
composer require spmt/magento2-spmt-se-updater
bin/magento setup:upgrade
```

Before the first skip, se-updater needs a trusted baseline for the generated-file mode you deploy with:

```bash
rust/se-updater/target/release/se-updater --root . prime --keep-generated
```

## Usage

```bash
bin/magento setup:upgrade --keep-generated       # se-updater: skip or native
bin/magento setup:upgrade --keep-generated -v    # same, with se-updater's decision explained
bin/magento setup:upgrade --standard             # Magento's own command
SE_UPDATER_NATIVE=1 bin/magento setup:upgrade    # Magento's own command, in-process
```

se-updater's output goes through this command's pipes, so the command decides for it: colours follow Symfony's decision for stdout (`--color always|never`), and when stderr is a terminal it asks for se-updater's one-line skip notice (`--skip-notice always`, only if the binary supports it). In CI and other non-terminal runs the notice is not printed.

The command also sets `SE_UPDATER_PHP` to the PHP binary running `bin/magento` (unless you set it yourself), so se-updater's scripts and its native fallback use the same PHP as the shop.

## Tests

```bash
php ../../vendor/bin/phpunit --configuration phpunit.xml.dist
```
