<?php

declare(strict_types=1);

namespace BEAR\Package\Annotation;

use Attribute;
use Ray\Di\Di\Qualifier;

/** Qualifies whether a POST can name another method */
#[Attribute(Attribute::TARGET_PARAMETER)]
#[Qualifier]
final class HttpMethodOverride
{
}
