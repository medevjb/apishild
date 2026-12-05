<?php

arch('no debugging helpers are left in application code')
    ->expect(['dd', 'dump', 'ray', 'var_dump', 'die'])
    ->not->toBeUsed();

arch('application code uses strict comparisons and typed declarations')
    ->expect('App')
    ->toUseStrictEquality();
