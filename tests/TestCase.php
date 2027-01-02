<?php

namespace Tests;

use Illuminate\Foundation\Testing\TestCase as BaseTestCase;

abstract class TestCase extends BaseTestCase
{
    /**
     * Symfony's test request says by itself that it reads English (en-us). The installed app says nothing, so the tests
     * don't either, unless one sends Accept-Language.
     */
    protected $serverVariables = ['HTTP_ACCEPT_LANGUAGE' => ''];
}
