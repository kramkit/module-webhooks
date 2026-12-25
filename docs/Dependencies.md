# Composer dependency review

## 2.4.0 store dependency check on December 25, 2026

The module manifest is unchanged from 2.3.0. Fresh Composer audits of both installed and locked packages on isolated stores confirmed the findings in the table below. Magento Open Source 2.4.7-p10 retained three advisories and ten abandoned packages. Magento Open Source 2.4.8-p5 retained two advisories and five abandoned packages. The stores used cached dependency metadata for setup. A successful integration run does not clear these audit findings. Keep security blocking enabled and review the actual store lock before deployment.

## 2.3.0 dependency check on December 25, 2026

Webhooks is a Magento extension. Its ZIP contains no vendor directory or store lock. A fresh dependency resolution of the module manifest with the official Magento repository selected 185 packages including Magento Framework 103.0.9. Direct requirements had no security advisories or abandoned packages. The full dependency tree had zero security advisories and one abandoned transitive dependency, `laminas/laminas-loader`, required by `laminas/laminas-http`.

Two new disposable installations used separate dependency locks resolved with cached package metadata. Their online Composer audits returned identical results for installed and locked packages on each installation.

| Magento Open Source | Advisories | Abandoned packages | Packages with advisories |
| --- | --- | --- | --- |
| 2.4.7-p10 | 3 | 10 | Flysystem 2.5.0 (1) and JWT Framework 3.4.13 (2) |
| 2.4.8-p5 | 2 | 5 | JWT Framework 3.4.13 (2) |

The affected IDs are `PKSA-w9tt-7782-78jx` for Flysystem and `PKSA-v91r-5yvq-6fb3` and `PKSA-nw7t-jkd4-nbqj` for JWT Framework. The 2.4.8-p5 installation also reports abandoned `phpfui/recaptcha` alongside four Laminas packages. Neither full store audit passes. Keep security blocking enabled and check the target store independently before deployment. These installations do not represent updates to an existing store or to the earlier test locks.

## Earlier dependency update trial

The following results cover separate Magento Open Source production dependency sets. They do not certify an existing merchant store. The historical baselines were reconstructed for disposable stores. Audit each real store using its own lock, including developer dependencies when present.

| Magento | Security advisories before → after | Abandoned before → after | Package changes |
| --- | --- | --- | --- |
| 2.4.7-p10 | 187 → 19 | 10 → 10 | 25 updates |
| 2.4.8-p5 | 174 → 18 | 4 → 4 | 28 updates and one new dependency |
| 2.4.9 | 3 → 1 | 5 → 5 | 2 updates |

Counts are per store and may include the same advisory in more than one environment. Every store still returned a failing complete audit. No advisory suppression, security policy exception, package alias or replacement was added. The Magento packages remained at their original versions.

## Verification on the earlier updated stores

Each store passed platform checks, module enablement, schema upgrade, dependency injection compilation, en_US Admin asset generation, database status and the queue status command. Each passed 122 unit tests with 871 assertions and 125 Magento integration checks (40 queue, 51 capture and 34 operations). The 2.4.7-p10 store used PHP 8.3.38. The other stores used PHP 8.4.18. All three used OpenSearch 2.12.0. MySQL versions were 8.0.45 for 2.4.7 and 2.4.8, and 8.4.8 for 2.4.9.

A synthetic worker delivery on each store returned HTTP 200 at both Postman Echo and Hookdeck. HTTPBingo returned 429 and 403 for the respective test routes. The queue scheduled a retry for 429 and recorded a terminal failure for 403. No live chat credentials or merchant events were used.

The lock and installed audits reported the same advisory IDs and abandoned packages. Replaying the helper against the three historical baselines reproduced every tested package version and distribution reference. Running it a second time left each lock byte-for-byte unchanged. The dry run preserved the original lock. Tests also confirmed a clean audit on the isolated PHPUnit installation and rejection of unsupported update targets, invalid command options, alternate manifests and missing locks.

## Repeat the checks

Run the helper from an isolated Magento root with Bash, the store’s PHP CLI and Composer 2.11.4. If Composer is a local PHAR, set `COMPOSER_PHAR` to its absolute path. Substitute the module path for a vendor installation. The helper uses Composer’s configured repositories and authentication. Review any existing audit exceptions in the store and global Composer settings before interpreting results.

~~~sh
helper=app/code/KramKit/Webhooks/Test/Audit/composer.sh
bash "$helper" --audit
bash "$helper" --plan
~~~

The audit checks the complete lock with abandoned packages set to fail. The default plan asks Composer to dry-run updates only for affected packages with tested upgrade paths. For a different Magento patch, run `--audit` and obtain a new compatibility review. A failed audit is a stop signal for release. A nonzero result can also indicate a solver or network error. Read the output before proceeding.

After reviewing the plan, work on a separate copy with a restorable lock. To prepare a new lock without installing code, run the following command.

~~~sh
bash "$helper" --update-lock
~~~

The update can write a partial improvement and still exit nonzero because it audits the resulting lock. Review the Composer output and lock diff, including additions or removals. Keep the matching manifest and original lock for rollback. The helper does not install packages, change the database, schedule jobs or deploy a store. The extension never runs it automatically.

On a disposable validation copy, install the reviewed lock using the project’s normal workflow. Check the installed dependencies separately. Rebuild Magento, verify the database, and run the [module tests](Verification.md).

~~~sh
composer check-platform-reqs
composer audit --locked --abandoned=fail
composer audit --abandoned=fail
~~~

## Remaining release blockers in the earlier locks

- **2.4.7-p10** requires `league/flysystem ^2.4` and `web-token/jwt-framework ^3.1`. The lock contains Flysystem 2.5.0 with one advisory (`PKSA-w9tt-7782-78jx`) and JWT Framework 3.4.9 with 18 advisories.
- **2.4.8-p5** requires `web-token/jwt-framework ^3.4`. The same 18 JWT advisories remain. Composer rejected all available versions in both permitted JWT ranges, including 3.4.13. Two advisories still affect that candidate, `PKSA-v91r-5yvq-6fb3` and `PKSA-nw7t-jkd4-nbqj`.
- **2.4.9** requires `predis/predis ^2.0`. Predis 2.4.1 has one advisory (`PKSA-b567-hr8h-6y87`). All available releases allowed by this constraint were blocked.
- The three stores still depend on abandoned Laminas Config, JSON, Loader and Text packages through ModuleManager, View, HTTP and Captcha. The 2.4.7 stack also requires Laminas Crypt, File, Mail, Math, MIME and OAuth. Magento 2.4.9 additionally uses `phpfui/recaptcha` through its security package. Updating the compatible parent packages did not remove these requirements.

Recheck when a maintained, compatible release is available or Adobe revises the Magento constraints. [Adobe’s release schedule](https://experienceleague.adobe.com/en/docs/commerce-operations/release/planning/schedule) lists January 12, 2027 for 2.4.7-p11, 2.4.8-p6 and 2.4.9-p1. The schedule does not guarantee a fix. Re-run dependency resolution with security blocking enabled and repeat both audits before clearing these findings.

## Verified package changes

An em dash means that this test did not change the package on that branch. Versions reflect the tested locks. A later Composer run can select newer compatible versions.

| Package | 2.4.7-p10 | 2.4.8-p5 | 2.4.9 |
| --- | --- | --- | --- |
| `aws/aws-sdk-php` | 3.381.2 → 3.415.6 | 3.382.0 → 3.415.6 | — |
| `composer/ca-bundle` | 1.5.11 → 1.6.2 | 1.5.12 → 1.6.2 | — |
| `composer/class-map-generator` | 1.7.3 → 1.9.2 | 1.7.3 → 1.9.2 | — |
| `composer/composer` | 2.9.8 → 2.11.4 | 2.9.8 → 2.11.4 | — |
| `giggsey/libphonenumber-for-php` | — | 9.0.30 → 9.0.46 | 9.0.45 → 9.0.46 |
| `giggsey/locale` | — | 2.9.0 → 2.10.0 | — |
| `guzzlehttp/guzzle` | 7.10.0 → 7.19.1 | 7.15.3 → 7.19.1 | — |
| `guzzlehttp/promises` | 2.3.0 → 2.6.2 | 2.5.2 → 2.6.2 | — |
| `guzzlehttp/psr7` | 2.9.0 → 2.13.8 | 2.13.0 → 2.13.8 | — |
| `laminas/laminas-db` | 2.21.0 → 2.22.2 | — | — |
| `laminas/laminas-filter` | 2.42.0 → 2.43.1 | 2.42.0 → 2.43.1 | — |
| `laminas/laminas-http` | 2.23.0 → 2.23.2 | 2.23.0 → 2.23.2 | — |
| `laminas/laminas-session` | 2.26.0 → 2.28.2 | 2.27.0 → 2.28.2 | — |
| `league/flysystem` | — | 3.34.0 → 3.36.0 | — |
| `mtdowling/jmespath.php` | 2.8.0 → 2.11.0 | 2.8.0 → 2.11.0 | — |
| `paragonie/sodium_compat` | v2.5.0 → v2.6.5 | v2.5.0 → v2.6.5 | — |
| `phpseclib/phpseclib` | 3.0.52 → 3.0.60 | 3.0.52 → 3.0.60 | — |
| `spomky-labs/otphp` | 11.4.2 → 11.6.1 | 11.4.2 → 11.6.1 | — |
| `spomky-labs/pki-framework` | 1.4.2 → 1.7.0 | 1.4.2 → 1.7.0 | 1.6.4 → 1.7.0 |
| `symfony/config` | v7.4.10 → v7.4.27 | v7.4.15 → v7.4.27 | — |
| `symfony/error-handler` | v7.4.8 → v7.4.27 | v7.4.15 → v8.1.15 | — |
| `symfony/filesystem` | v7.4.11 → v7.4.27 | v7.4.15 → v8.2.2 | — |
| `symfony/http-client` | v7.4.9 → v7.4.27 | v7.4.15 → v7.4.27 | — |
| `symfony/http-foundation` | v7.4.8 → v7.4.27 | v7.4.15 → v8.2.2 | — |
| `symfony/http-kernel` | v7.4.11 → v7.4.27 | v7.4.15 → v7.4.27 | — |
| `symfony/mailer` | — | v6.4.43 → v6.4.53 | — |
| `symfony/mime` | — | v6.4.43 → v6.4.53 | — |
| `symfony/polyfill-deepclone` | — | Added v1.44.1 | — |
| `symfony/polyfill-intl-idn` | v1.37.0 → v1.43.0 | — | — |
| `symfony/yaml` | v7.4.11 → v7.4.27 | v7.4.15 → v7.4.27 | — |
| `webonyx/graphql-php` | v15.32.3 → v15.54.6 | v15.32.3 → v15.54.6 | — |
