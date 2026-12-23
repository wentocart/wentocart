#!/usr/bin/env bash
# Build merchant install zip from this clone (any path / any drive).
# Output: dist/wentocart.zip (override with WENTO_ZIP_OUT=/path/to/file.zip)
set -euo pipefail

ROOT="$(cd "$(dirname "$0")/.." && pwd)"
PKG="$ROOT/package"
DIST="${WENTO_ZIP_OUT:-$ROOT/dist/wentocart.zip}"
DIST_DIR="$(dirname "$DIST")"
STAGING="$DIST_DIR/.staging-inner"
WRAPPER="$DIST_DIR/.staging-wrapper"

cleanup() {
  rm -rf "$STAGING" "$WRAPPER"
}
trap cleanup EXIT

if [[ ! -f "$ROOT/artisan" ]]; then
  echo "Could not find artisan next to package/" >&2
  exit 1
fi

cd "$ROOT"

require_build_tools() {
  local missing=0
  for cmd in php composer node npm tar; do
    if ! command -v "$cmd" >/dev/null 2>&1; then
      echo "Missing command: $cmd" >&2
      missing=1
    fi
  done
  if [[ "$missing" -ne 0 ]]; then
    print_ubuntu_tool_help
    exit 1
  fi
  if ! php -r 'exit(version_compare(PHP_VERSION, "8.3.0", ">=") ? 0 : 1);'; then
    echo "PHP $(php -r 'echo PHP_VERSION;') is too old. The zip build needs PHP 8.3 or newer as the \`php\` on PATH." >&2
    print_ubuntu_tool_help
    exit 1
  fi
  if ! php -r 'foreach (["ctype","curl","dom","fileinfo","mbstring","openssl","phar","tokenizer","xml","zip"] as $ext) { if (!extension_loaded($ext)) { fwrite(STDERR, "PHP extension missing: $ext\n"); exit(1); } }'; then
    print_ubuntu_tool_help
    exit 1
  fi
  if ! composer -V 2>/dev/null | grep -q 'Composer version 2\.'; then
    echo "Composer 2 is required (composer -V)." >&2
    print_ubuntu_tool_help
    exit 1
  fi
  # Vite 8: ^20.19.0 || >=22.12.0. Ubuntu apt nodejs (18.x, or 22.0–22.11) cannot build assets.
  if ! node -e 'const p=process.versions.node.split(".").map(Number); const M=p[0], m=p[1]||0; const ok=(M===20&&m>=19)||(M===22&&m>=12)||M>22; if(!ok) process.exit(1);'; then
    echo "Node $(node -v) is too old. Need Node 20.19+ or 22.12+ (Vite 8)." >&2
    print_ubuntu_tool_help
    exit 1
  fi
  if [[ ! -f package-lock.json ]]; then
    echo "package-lock.json is missing. Keep it next to package.json so npm ci is the same on every machine." >&2
    exit 1
  fi
  if ! node -e 'const fs=require("fs"); const pkg=JSON.parse(fs.readFileSync("package.json","utf8")); const lock=JSON.parse(fs.readFileSync("package-lock.json","utf8")); const root=(lock.packages&&lock.packages[""])||{}; const keys=["dependencies","devDependencies","optionalDependencies"]; for (const key of keys) { const a=JSON.stringify(Object.fromEntries(Object.entries(pkg[key]||{}).sort())); const b=JSON.stringify(Object.fromEntries(Object.entries(root[key]||{}).sort())); if (a!==b) { console.error("package.json and package-lock.json do not match ("+key+")."); console.error("Copy both files from the same project revision. Do not edit package.json without regenerating the lockfile."); process.exit(1);} }'; then
    exit 1
  fi
  local avail_kb
  avail_kb="$(df -Pk "$ROOT" | awk 'NR==2 {print $4}')"
  if [[ -n "${avail_kb}" && "${avail_kb}" -lt 1500000 ]]; then
    echo "Need about 1.5 GB free on $(df -P "$ROOT" | awk 'NR==2 {print $6}') to stage and compress the install zip. Free now: $((avail_kb / 1024)) MB." >&2
    exit 1
  fi
  echo "Build tools: PHP $(php -r 'echo PHP_VERSION;'), Node $(node -v), $(composer -V | head -n1)"
}

print_ubuntu_tool_help() {
  echo "" >&2
  echo "Ubuntu packages for this build:" >&2
  echo "  sudo apt install -y php8.3-cli php8.3-mbstring php8.3-xml php8.3-curl php8.3-zip php8.3-gd php8.3-mysql composer" >&2
  echo "Ubuntu 22.04 does not ship PHP 8.3 in the default apt repos. Use a PHP 8.3 build and make \`php -v\` print 8.3." >&2
  echo "Ubuntu's apt nodejs package is too old for this Vite build. Install Node.js 20.19+ or 22.12+ from https://nodejs.org/ or nvm, then open a new terminal." >&2
}

require_build_tools

if [[ ! -f vendor/autoload.php ]]; then
  echo "Running composer install --no-dev…"
  composer install --no-dev --prefer-dist --no-interaction --optimize-autoloader
fi

# Always rebuild frontend assets for the merchant zip. Skipping when
# public/build/manifest.json already exists shipped stale Host / extension
# navigation bundles after source-only merges.
if [[ "${WENTO_SKIP_FRONTEND_BUILD:-0}" == "1" ]]; then
  echo "Skipping frontend build (WENTO_SKIP_FRONTEND_BUILD=1)."
else
  if [[ ! -d node_modules ]] || [[ package-lock.json -nt node_modules ]]; then
    echo "Running npm ci…"
    npm ci --no-fund --no-audit
  else
    echo "Reusing node_modules (package-lock.json unchanged)."
  fi
  echo "Running npm run build…"
  npm run build
fi

if [[ ! -f vendor/autoload.php ]]; then
  echo "vendor/autoload.php missing" >&2
  exit 1
fi
if [[ ! -f public/build/manifest.json ]]; then
  echo "public/build/manifest.json missing" >&2
  exit 1
fi
php "$PKG/verify-admin-build.php" "$ROOT/public/build/manifest.json"

rm -rf "$STAGING" "$WRAPPER"
mkdir -p "$STAGING" "$WRAPPER" "$DIST_DIR"

echo "Staging shop tree…"
# Security: stage from the committed tree (git archive HEAD), never the working
# directory, so untracked local files (DB dumps, backups, SQLite files, .env,
# install drafts, logs) cannot end up in the merchant zip. Only the freshly
# built frontend assets are taken from the working tree afterwards.
if ! git -C "$ROOT" rev-parse --verify -q HEAD >/dev/null 2>&1; then
  echo "The release zip is built from git HEAD; $ROOT is not a git checkout with a commit." >&2
  exit 1
fi
if [[ -n "$(git -C "$ROOT" status --porcelain --untracked-files=no 2>/dev/null)" ]]; then
  echo "Warning: uncommitted changes to tracked files are NOT included (zip is built from HEAD $(git -C "$ROOT" rev-parse --short HEAD))." >&2
fi
SOURCE="$DIST_DIR/.staging-source"
rm -rf "$SOURCE"
mkdir -p "$SOURCE"
trap 'cleanup; rm -rf "$SOURCE"' EXIT
git -C "$ROOT" archive --format=tar HEAD | tar -C "$SOURCE" -xf -
# Built assets are generated (not committed in this exact form): take them from the build above.
rm -rf "$SOURCE/public/build"
mkdir -p "$SOURCE/public"
cp -a "$ROOT/public/build" "$SOURCE/public/build"
# tar is reliable across environments; rsync can hang under some sandboxes.
tar -C "$SOURCE" \
  --exclude='node_modules' \
  --exclude='./node_modules' \
  --exclude='.git' \
  --exclude='.cursor' \
  --exclude='.idea' \
  --exclude='.vscode' \
  --exclude='.phpunit.cache' \
  --exclude='package' \
  --exclude='public/hot' \
  --exclude='public/storage' \
  --exclude='storage/logs' \
  --exclude='storage/pail' \
  --exclude='tests' \
  --exclude='docs' \
  --exclude='agent-skills' \
  --exclude='bin' \
  --exclude='extension-src' \
  --exclude='tools' \
  --exclude='extensions' \
  --exclude='headless' \
  --exclude='mobile' \
  --exclude='docker' \
  --exclude='plugin-packs' \
  --exclude='plugins' \
  --exclude='dist' \
  --exclude='.env' \
  --exclude='.env.backup' \
  --exclude='.env.production' \
  --exclude='auth.json' \
  --exclude='php.path' \
  --exclude='composer.phar' \
  --exclude='php.d' \
  --exclude='.php-uploads.ini' \
  --exclude='helper.port' \
  --exclude='_ide_helper.php' \
  --exclude='Homestead.json' \
  --exclude='Homestead.yaml' \
  --exclude='.phpunit.result.cache' \
  --exclude='public/fonts-manifest.dev.json' \
  --exclude='public/themes' \
  --exclude='setup/install-status.json' \
  --exclude='setup/install-job.json' \
  --exclude='setup/cli-worker.log' \
  --exclude='setup/install-worker.lock' \
  --exclude='setup/prepare-worker.lock' \
  --exclude='storage/framework/cache/data' \
  --exclude='storage/framework/sessions' \
  --exclude='storage/framework/views' \
  --exclude='INSTALL.bat' \
  --exclude='INSTALL.sh' \
  --exclude='start-installer.bat' \
  --exclude='start-installer.sh' \
  --exclude='AGENTS.md' \
  --exclude='phpunit.xml' \
  --exclude='docker-compose.yml' \
  --exclude='.dockerignore' \
  --exclude='.editorconfig' \
  --exclude='.npmrc' \
  --exclude='vendor' \
  --exclude='storefront' \
  --exclude='resources/js' \
  --exclude='resources/css' \
  --exclude='database/factories' \
  --exclude='database/migrations' \
  --exclude='database/schema/sqlite-schema.sql' \
  --exclude='scripts' \
  --exclude='.github' \
  --exclude='package.json' \
  --exclude='package-lock.json' \
  --exclude='vite.config.js' \
  --exclude='README.md' \
  --exclude='serve-shop.sh' \
  -cf - . | tar -C "$STAGING" -xf -
rm -f \
  "$STAGING/storage/app/installed.lock" \
  "$STAGING/storage/app/installing.lock" \
  "$STAGING/storage/app/tidy-installer" \
  "$STAGING/setup/status.json" \
  "$STAGING/storage/app/install-answers.json" \
  "$STAGING/storage/framework/setup-status.json" \
  "$STAGING/storage/framework/install-status.json" \
  "$STAGING/storage/framework/install-job.json" \
  "$STAGING"/storage/*.key \
  "$STAGING"/storage/*.json \
  "$STAGING"/bootstrap/cache/*.php

# Excludes drop these directories. A fresh install still needs them writable.
mkdir -p \
  "$STAGING/storage/logs" \
  "$STAGING/storage/framework/cache/data" \
  "$STAGING/storage/framework/sessions" \
  "$STAGING/storage/framework/views" \
  "$STAGING/bootstrap/cache"
for dir in \
  storage/logs \
  storage/framework \
  storage/framework/cache \
  storage/framework/cache/data \
  storage/framework/sessions \
  storage/framework/views \
  bootstrap/cache
do
  if [[ ! -f "$STAGING/$dir/.gitignore" ]]; then
    printf '*\n!.gitignore\n' > "$STAGING/$dir/.gitignore"
  fi
done
find "$STAGING" -type f \( -name '*.log' -o -name '.DS_Store' -o -name 'Thumbs.db' \) -delete

echo "Installing production PHP packages…"
composer install --no-dev --prefer-dist --no-interaction --optimize-autoloader --working-dir="$STAGING"
php "$PKG/export-ui-catalog.php" "$ROOT" "$STAGING/resources/i18n/ui-source.json"

if [[ ! -f "$STAGING/vendor/autoload.php" ]]; then
  echo "staging missing vendor/autoload.php" >&2
  exit 1
fi
if [[ ! -f "$STAGING/public/build/manifest.json" ]]; then
  echo "staging missing public/build/manifest.json" >&2
  exit 1
fi
# The release ships only the bundled payment extensions (Stripe and PayPal). The installer installs and
# enables them; they stay hidden at checkout until the merchant saves keys. Everything else comes from
# the marketplace.
BUNDLED_EXTENSIONS=(weblytic/wtsstripe weblytic/wtspaypal)
rm -rf "$STAGING/extensions"
mkdir -p "$STAGING/extensions"
printf '*\n!.gitignore\n!README.md\n!index.php\n!weblytic/\nweblytic/*\n!weblytic/index.php\n!weblytic/wtsstripe/\n!weblytic/wtspaypal/\n' > "$STAGING/extensions/.gitignore"
for f in README.md index.php weblytic/index.php; do
  if [[ -f "$ROOT/extensions/$f" ]]; then
    mkdir -p "$STAGING/extensions/$(dirname "$f")"
    cp "$ROOT/extensions/$f" "$STAGING/extensions/$f"
  fi
done
for bundled in "${BUNDLED_EXTENSIONS[@]}"; do
  if [[ ! -f "$ROOT/extensions/$bundled/app.json" ]]; then
    echo "bundled extension $bundled is missing from extensions/" >&2
    exit 1
  fi
  mkdir -p "$STAGING/extensions/$(dirname "$bundled")"
  cp -a "$ROOT/extensions/$bundled" "$STAGING/extensions/$bundled"
done
# Exactly the bundled extensions, nothing more.
shipped="$(cd "$STAGING/extensions" && find . -name app.json -printf '%h\n' | sed 's#^\./##' | sort | tr '\n' ' ')"
expected="$(printf '%s\n' "${BUNDLED_EXTENSIONS[@]}" | sort | tr '\n' ' ')"
if [[ "$shipped" != "$expected" ]]; then
  echo "release zip must ship exactly: $expected (found: $shipped)" >&2
  exit 1
fi

# config/admin-path.php holds the shop's own admin address. A shop without it uses /admin, so leaving it
# out keeps a merchant's custom address when they copy a new release over their files.
rm -f "$STAGING/config/admin-path.php"

# Pre-publish Classic so install can skip a ~60MB theme copy on first demo run.
THEME_SRC="$STAGING/themes/classic"
THEME_DST="$STAGING/public/themes/classic"
if [[ -d "$THEME_SRC/assets" && -f "$THEME_SRC/theme.json" ]]; then
  echo "Pre-publishing Classic theme assets into public/themes…"
  rm -rf "$THEME_DST"
  mkdir -p "$THEME_DST"
  cp -a "$THEME_SRC/assets" "$THEME_DST/"
  cp -a "$THEME_SRC/theme.json" "$THEME_DST/"
  [[ -d "$THEME_SRC/dist" ]] && cp -a "$THEME_SRC/dist" "$THEME_DST/"
  for f in preview.svg preview.png preview.webp settings_schema.json; do
    [[ -f "$THEME_SRC/$f" ]] && cp -a "$THEME_SRC/$f" "$THEME_DST/"
  done
fi

# Never ship the packager's folder RewriteBase (e.g. /wento/4/) — Apache 404s
# /admin/login on every other install path before Laravel can fix .htaccess.
echo "Writing path-agnostic Apache .htaccess for the merchant zip…"
cp "$PKG/preinstall.htaccess" "$STAGING/.htaccess"
mkdir -p "$STAGING/app/Domain/Installer"
cp "$PKG/preinstall.htaccess" "$STAGING/app/Domain/Installer/preinstall.htaccess"
if [[ -f "$STAGING/public/.htaccess" ]]; then
  php -r '$f=$argv[1]; $b=file_get_contents($f); $b=preg_replace("/^\\s*RewriteBase\\s+\\S+/mi","RewriteBase /",$b,1); file_put_contents($f,$b);' \
    "$STAGING/public/.htaccess"
fi

# Security: last line of defence. Fail the build if anything secret or
# machine-specific slipped into the staged tree.
check_release_tree() {
  local tree="$1" bad
  bad="$(cd "$tree" && find . -type f \( \
      -name '.env' -o -name '.env.*' -o -name 'auth.json' \
      -o -iname '*.sql' -o -iname '*.sql.gz' -o -iname '*.sqlite' -o -iname '*.sqlite3' -o -iname '*.sqlite-*' -o -iname '*.db' \
      -o -iname '*.bak' -o -iname '*.dump' -o -iname 'install-draft.json' -o -iname 'install-answers.json' \
      -o -path './storage/framework/*.json' -o -path './storage/*.json' -o -path './storage/*.key' \
      -o -path './storage/logs/*' -o -path './storage/app/backups/*' -o -path './storage/app/upgrade-backups/*' \
      -o -path '*/backups/*' -o -path './storage/app/installed.lock' \
    \) \
    ! -path './.env.example' \
    ! -path './database/schema/mysql-schema.sql' \
    ! -path './storage/logs/.gitignore' \
    ! -path './storage/logs/.htaccess' \
    ! -path './vendor/*' \
    -print)"
  if [[ -n "$bad" ]]; then
    echo "Refusing to build: the release tree contains files that must not ship:" >&2
    echo "$bad" >&2
    exit 1
  fi
}
check_release_tree "$STAGING"

INNER="$WRAPPER/shop.zip"
echo "Compressing inner shop.zip…"
php "$PKG/zip-tree.php" pack "$STAGING" "$INNER"

for name in index.php checks.php install-guide.php system-check.php installer.css unpack.js preinstall.htaccess logo.jpeg Install.vbs install.sh server.php .htaccess; do
  cp "$PKG/$name" "$WRAPPER/$name"
done
cp "$ROOT/scripts/install/helper.php" "$WRAPPER/helper.php"
chmod +x "$WRAPPER/install.sh" 2>/dev/null || true

echo "Compressing outer $(basename "$DIST")…"
rm -f "$DIST"
php "$PKG/zip-tree.php" pack "$WRAPPER" "$DIST"

echo "Verifying…"
php -d memory_limit=512M "$PKG/zip-tree.php" verify "$DIST"

# Release signing (docs/UPGRADE.md "Signed releases"): write <zip>.sig when a signing key is set.
rm -f "$DIST.sig"
if [[ -n "${WENTO_RELEASE_SIGNING_KEY:-}" ]]; then
  echo "Signing $(basename "$DIST") with $WENTO_RELEASE_SIGNING_KEY…"
  php "$PKG/release-signing.php" sign "$WENTO_RELEASE_SIGNING_KEY" "$DIST" "$DIST.sig"
else
  echo "WENTO_RELEASE_SIGNING_KEY is not set: the ZIP is UNSIGNED (no $(basename "$DIST").sig written)."
fi

ls -lh "$DIST"
echo "Send this file to the customer: $DIST"
