<?php

/*
 | T-458 — Livewire calls tmpfile() unqualified from this namespace, and PHP
 | looks for a function in the calling namespace before the global one. This
 | one is found first, everywhere, and hands back PHP's own tmpfile() wherever
 | that works; see App\Support\TemporaryFile.
 */

namespace Livewire\Features\SupportFileUploads;

use App\Support\TemporaryFile;

if (! \function_exists(__NAMESPACE__.'\tmpfile')) {
    /** @return resource|false */
    function tmpfile()
    {
        return TemporaryFile::open();
    }
}
