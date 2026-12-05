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

Release binaries come from [speedupmate/se-updater releases](https://github.com/speedupmate/se-updater/releases); the installer below puts the matching one at the first path.

## Install

### 1. The module

```bash
composer require spmt/magento2-spmt-se-updater
bin/magento setup:upgrade
```

### 2. The se-updater binary

On a fresh installation Composer creates the installer proxy `vendor/bin/install-se-updater.php`. If the package was installed before the installer existed, refresh its locked metadata first with `composer update spmt/magento2-spmt-se-updater`. Then:

```bash
vendor/bin/install-se-updater.php
```

The installer (PHP ext-curl, already required by Magento) detects Linux/macOS and x64/arm64, resolves the latest [speedupmate/se-updater](https://github.com/speedupmate/se-updater) release, checks each asset against the SHA-256 digest GitHub reports and against `sha256sums.txt`, and installs the binary at:

```text
vendor/spmt/magento2-spmt-se-updater/bin/se-updater
```

Without the Composer proxy, run `vendor/spmt/magento2-spmt-se-updater/bin/install-se-updater.php` directly.

| Option | What it does |
| --- | --- |
| `--version v0.1.0` | Install a specific release tag instead of the latest. Defaults to `SPMT_SE_UPDATER_VERSION` when set. |
| `--platform linux-arm64` | Override platform detection (`linux-x64`, `linux-arm64`, `macos-x64`, `macos-arm64`). |
| `--force` | Replace a symlink or a binary that is not the selected release. |
| `--install-dir /path/to/bin` | Install into another directory (the companion only looks at the two paths above). |

GitHub limits API requests without a token per IP address; on shared CI runners the installer can stop with HTTP 403. Set `GITHUB_TOKEN` (or `GH_TOKEN`) to any GitHub token; it is sent to `api.github.com` only.

The binary is replaced when the selected release's archive digest changes. `se-updater.release-stamp` only avoids repeat downloads; anyone who can write the install directory can forge it.

### 3. Optional Composer automation

Composer runs scripts only from the project's root `composer.json`. To install or update the binary automatically, merge:

```json
{
    "scripts": {
        "install-se-updater": [
            "@php vendor/spmt/magento2-spmt-se-updater/bin/install-se-updater.php"
        ],
        "post-install-cmd": ["@install-se-updater"],
        "post-update-cmd": ["@install-se-updater"]
    }
}
```

A download or verification failure then stops the Composer command; `--no-scripts` skips it.

### 4. First run

Before the first skip, se-updater needs a trusted baseline for the generated-file mode you deploy with:

```bash
vendor/spmt/magento2-spmt-se-updater/bin/se-updater --root . prime --keep-generated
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
