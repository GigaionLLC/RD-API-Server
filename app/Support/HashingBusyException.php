<?php

namespace App\Support;

use RuntimeException;

/**
 * No password-hashing slot became free within the configured wait.
 *
 * Thrown instead of hashing anyway (see HashingConcurrency). The message is user-facing: the
 * login controllers and the exception renderer show it as "try again in a moment", and it says
 * nothing about the server's internals.
 */
class HashingBusyException extends RuntimeException {}
