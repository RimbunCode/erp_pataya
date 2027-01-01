<?php

namespace App\Exceptions\Core;

use LogicException;

/** Penolakan aturan bisnis: dijawab 422 (`bootstrap/app.php`), tetap tertangkap `catch (LogicException)`. */
class BusinessRuleException extends LogicException {}
