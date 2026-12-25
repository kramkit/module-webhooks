#!/usr/bin/env bash
# Run from the Magento root. Only --update-lock asks Composer to change the lock.
set -euo pipefail

mode="${1:---plan}"
case "$mode" in
    --audit|--plan|--update-lock) ;;
    *) echo "Usage: bash composer.sh [--audit|--plan|--update-lock]" >&2; exit 2 ;;
esac
if [[ $# -gt 1 || ! -f composer.json || ! -f composer.lock ]]; then
    echo "Run this command from a Magento installation with a composer.lock file." >&2
    exit 2
fi
if [[ -n "${COMPOSER:-}" && "${COMPOSER:-}" != composer.json ]]; then
    echo "Unset COMPOSER to use the current Magento root." >&2
    exit 2
fi
if [[ -n "${COMPOSER_NO_BLOCKING:-}" || -n "${COMPOSER_NO_SECURITY_BLOCKING:-}" ]]; then
    echo "Run with the Composer security policy enabled." >&2
    exit 2
fi

cli=(composer)
if [[ -n "${COMPOSER_PHAR:-}" ]]; then
    cli=(php "${COMPOSER_PHAR:-}")
fi
run_composer() {
    "${cli[@]}" --no-interaction --no-scripts "$@"
}
audit_lock() {
    run_composer audit --locked --abandoned=fail "$@"
}
if [[ "$mode" == --audit ]]; then
    audit_lock
    exit 0
fi

# Composer returns a nonzero status for real audit findings as well as command failures.
status=0
report=$(audit_lock --format=json) || status=$?
if [[ "$status" -gt 1 ]]; then
    echo "The initial audit failed. No updates were attempted." >&2
    exit "$status"
fi

selection=$(php -r '
    $audit = json_decode(stream_get_contents(STDIN), true, 512, JSON_THROW_ON_ERROR);
    if (!is_array($audit["advisories"] ?? null) || !is_array($audit["abandoned"] ?? null)) {
        throw new RuntimeException("Expected a complete Composer audit report.");
    }
    $lock = json_decode(file_get_contents("composer.lock"), true, 512, JSON_THROW_ON_ERROR);
    $versions = array_column($lock["packages"], "version", "name");
    $release = $versions["magento/product-community-edition"] ?? "";
    if (!in_array($release, ["2.4.7-p10", "2.4.8-p5", "2.4.9"], true)) {
        fwrite(STDERR, "No update plan for this Magento patch level. Use --audit.\n");
        exit(2);
    }
    // Limit changes to audited packages with tested upgrade paths on each release.
    $common = [
        "aws/aws-sdk-php", "composer/composer", "guzzlehttp/guzzle", "guzzlehttp/psr7",
        "laminas/laminas-filter", "laminas/laminas-http", "laminas/laminas-session",
        "mtdowling/jmespath.php", "paragonie/sodium_compat", "phpseclib/phpseclib",
        "spomky-labs/otphp", "spomky-labs/pki-framework", "symfony/config",
        "symfony/error-handler", "symfony/filesystem", "symfony/http-client",
        "symfony/http-foundation", "symfony/http-kernel", "symfony/yaml", "webonyx/graphql-php"
    ];
    $tested = match ($release) {
        "2.4.7-p10" => [...$common, "laminas/laminas-db", "symfony/polyfill-intl-idn"],
        "2.4.8-p5" => [...$common, "giggsey/libphonenumber-for-php", "league/flysystem", "symfony/mailer", "symfony/mime"],
        "2.4.9" => ["giggsey/libphonenumber-for-php", "spomky-labs/pki-framework"],
    };
    foreach (array_intersect($tested, array_keys($audit["advisories"]), array_keys($versions)) as $name) {
        echo $name, PHP_EOL;
    }
' <<< "$report")
if [[ -n "$selection" ]]; then
    targets=()
    while IFS= read -r package; do
        targets+=("$package")
    done <<< "$selection"
    options=(--no-install --with-dependencies --minimal-changes)
    if [[ "$mode" == --plan ]]; then
        options+=(--dry-run)
    fi
    run_composer update "${options[@]}" "${targets[@]}"
else
    echo "No tested updates apply to the current advisory set."
fi

# Always report the entire lock, including unmaintained packages and unresolved findings.
audit_lock
