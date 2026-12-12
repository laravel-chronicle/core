<?php

declare(strict_types=1);

namespace Chronicle\Tests\Fakes;

use Chronicle\Verification\ExportVerifier;

/**
 * An export verifier extended by an application. A named class, as PHP 8.2
 * has no readonly anonymous ones.
 */
readonly class ExtendedExportVerifier extends ExportVerifier {}
