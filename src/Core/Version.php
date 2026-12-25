<?php

namespace Argos\Core;

use Composer\InstalledVersions;

/** SDK identity. It travels only in HTTP headers: the ingest DTOs reject unknown body fields. */
final class Version
{
    public const PACKAGE = 't3zcadev/argos-laravel';

    public static function current(): string
    {
        try {
            return (string) (InstalledVersions::getPrettyVersion(self::PACKAGE) ?: 'dev');
        } catch (\Throwable $e) {
            return 'dev';
        }
    }
}
