<?php
declare(strict_types=1);

namespace MonkeysLegion\Testing\Fakes;

use Psr\SimpleCache\InvalidArgumentException;

final class InvalidCacheKey extends \InvalidArgumentException implements InvalidArgumentException {}
