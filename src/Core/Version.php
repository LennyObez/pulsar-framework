<?php

declare(strict_types=1);

namespace Pulsar\Core;

use Composer\InstalledVersions;
use NoDiscard;
use Pulsar\Api\Api;

use function dirname;
use function is_string;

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
            $pretty = self::versionOfThisCopy($installed['versions'][self::PACKAGE_NAME] ?? []);

            if ($pretty === null) {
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
     * What a vendor tree's dataset says of the framework, or null unless it installed THIS copy:
     * another tree registered in the process may list another copy, or none.
     *
     * @param array<string, mixed> $framework
     */
    private static function versionOfThisCopy(array $framework): ?string
    {
        $pretty = $framework['pretty_version'] ?? null;
        $installPath = $framework['install_path'] ?? null;

        if (!is_string($installPath) || realpath($installPath) !== realpath(dirname(__DIR__, 2))) {
            return null;
        }

        return is_string($pretty) && $pretty !== '' ? $pretty : null;
    }
}
