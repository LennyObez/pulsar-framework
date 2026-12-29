<?php

declare(strict_types=1);

namespace Pulsar\Core;

use Composer\InstalledVersions;
use NoDiscard;
use Pulsar\Api\Api;

use function dirname;

/**
 * The single declaration of the framework's version: composer.json carries none, the release tag is
 * verified against these constants, and `composer version:sync` derives every other statement.
 * @api
 */
#[Api(since: '1.0.0-rc.1')]
final class Version
{
    public const int MAJOR = 1;
    public const int MINOR = 0;
    public const int PATCH = 0;

    /** Pre-release suffix including the leading hyphen, or '' for stable releases. */
    public const string PRERELEASE_SUFFIX = '-rc.12';

    /** The minor line of PHP that the framework is written for: a new application and a new extension ask for it. */
    public const string PHP_LINE = '8.6';

    /** The oldest release of that line without a published advisory when it was chosen, as composer.json requires it. */
    public const string REQUIRED_PHP = '8.6.1';

    /**
     * The Composer package name of the framework itself.
     *
     * The single place this repository spells its own package name. Anything that
     * has to name it -- the runtime version lookup below, the `composer.json` that
     * `pulsar init` writes for a new project -- derives it from here rather than
     * restating it.
     */
    public const string PACKAGE_NAME = 'pulsar/framework';

    /**
     * The full version, e.g. "1.2.3-rc.4": these constants for the root package, since Composer knows only
     * a branch name there; for a dependency, what Composer resolved, a tag without its leading `v` or a branch.
     */
    #[NoDiscard]
    public static function full(): string
    {
        foreach (class_exists(InstalledVersions::class, false) ? InstalledVersions::getAllRawData() : [] as $installed) {
            $framework = $installed['versions'][self::PACKAGE_NAME] ?? [];
            $pretty = $framework['pretty_version'] ?? '';

            if ($pretty === '' || !self::isThisCopy($framework['install_path'] ?? '')) {
                continue;
            }

            if ($installed['root']['name'] === self::PACKAGE_NAME) {
                break;
            }

            return str_starts_with(strtolower($pretty), 'v') ? substr($pretty, 1) : $pretty;
        }

        return self::short() . self::PRERELEASE_SUFFIX;
    }

    /**
     * Get the short version string (major.minor.patch).
     */
    #[NoDiscard]
    public static function short(): string
    {
        return self::MAJOR . '.' . self::MINOR . '.' . self::PATCH;
    }

    /**
     * Whether a vendor tree's dataset speaks of THIS copy: another tree registered in the process may list
     * another one, or none.
     */
    private static function isThisCopy(string $installPath): bool
    {
        return $installPath !== '' && realpath($installPath) === realpath(dirname(__DIR__, 2));
    }
}
