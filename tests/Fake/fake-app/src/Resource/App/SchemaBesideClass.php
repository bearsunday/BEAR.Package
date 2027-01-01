<?php

declare(strict_types=1);

namespace FakeVendor\HelloWorld\Resource\App;

use BEAR\Resource\Annotation\JsonSchema;
use BEAR\Resource\ResourceObject;

class SchemaBesideClass extends ResourceObject
{
    #[JsonSchema]
    public function onGet(): static
    {
        $this->body = ['name' => 'bear'];

        return $this;
    }
}
