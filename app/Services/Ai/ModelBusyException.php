<?php

namespace App\Services\Ai;

use RuntimeException;

/** Model Gemini sibuk / kena batas sementara (HTTP 429/500/503) setelah beberapa kali dicoba. */
class ModelBusyException extends RuntimeException {}
