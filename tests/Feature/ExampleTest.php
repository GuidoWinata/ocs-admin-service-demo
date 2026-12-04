<?php

namespace Tests\Feature;

use Tests\TestCase;

class ExampleTest extends TestCase
{
    public function test_the_application_opens_the_release_manager(): void
    {
        $this->get('/')->assertRedirect('/releases');
    }
}
