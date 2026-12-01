<?php

namespace App\Services\Freezer;

use RuntimeException;

/** A driver-task change or stock-take the rules refuse; the message is shown to the person as is. */
class StockTakeRefused extends RuntimeException {}
