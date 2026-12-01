<?php

use Illuminate\Contracts\Console\Kernel;
use Livewire\Livewire;
use Tests\Fixtures\AnalyticsFloatingFieldFixture;

require dirname(__DIR__, 3).'/vendor/autoload.php';
$app = require dirname(__DIR__, 3).'/bootstrap/app.php';
$app->make(Kernel::class)->bootstrap();
$app->setLocale('fa');

require_once dirname(__DIR__, 2).'/Fixtures/AnalyticsFloatingFieldFixture.php';

echo Livewire::mount(AnalyticsFloatingFieldFixture::class, ['prefilled' => in_array('--prefilled', $argv ?? [], true)]);
