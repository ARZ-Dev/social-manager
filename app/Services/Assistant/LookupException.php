<?php

namespace App\Services\Assistant;

/** A lookup the model asked for isn't possible. The message goes back to the model. */
class LookupException extends \RuntimeException
{
}
