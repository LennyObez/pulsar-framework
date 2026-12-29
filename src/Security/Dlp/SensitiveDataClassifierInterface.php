<?php

declare(strict_types=1);

namespace Pulsar\Security\Dlp;

use Pulsar\Api\Api;

/**
 * Classifies free text for sensitive data; {@see SensitivePatternRegistry} ships it.
 *
 * An implementation that did not examine the content must not report
 * {@see DlpScanStatus::Completed}: the AI egress guard refuses anything else (ADR-0079).
 * @api
 */
#[Api(since: '1.0.0-rc.12')]
interface SensitiveDataClassifierInterface
{
    public function scan(string $content): DlpScanResult;
}
