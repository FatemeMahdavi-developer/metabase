<?php

namespace App\Domain\Analytics\Drivers;

/** Optional metadata for the most recently executed SELECT, including empty results. */
interface ProvidesResultColumns
{
    /** @return array<int, array{key: string, label: string, type: string, raw_type: string}> */
    public function resultColumns(): array;
}
