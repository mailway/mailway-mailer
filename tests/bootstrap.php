<?php

use Symfony\Component\Mailer\Test\AbstractTransportFactoryTestCase;
use Symfony\Component\Mailer\Test\IncompleteDsnTestTrait;
use Symfony\Component\Mailer\Test\TransportFactoryTestCase;

require dirname(__DIR__).'/vendor/autoload.php';

// The factory test extends Symfony's AbstractTransportFactoryTestCase, as
// Symfony's own mailer bridges do. It arrived in Symfony 7.2; before that
// (the 6.4 floor) the same tests are TransportFactoryTestCase, which runs the
// incomplete-DSN test itself, so the trait has nothing to add there.
if (!class_exists(AbstractTransportFactoryTestCase::class)) {
    class_alias(TransportFactoryTestCase::class, AbstractTransportFactoryTestCase::class);
}

if (!trait_exists(IncompleteDsnTestTrait::class)) {
    require __DIR__.'/Polyfill/IncompleteDsnTestTrait.php';
}
