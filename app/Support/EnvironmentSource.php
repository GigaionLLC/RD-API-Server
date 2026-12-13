<?php

namespace App\Support;

use Illuminate\Support\Env;

/**
 * Answers one question for the settings screen: did the operator set this environment
 * variable? A variable that is present but empty counts as unset, because the shipped Compose
 * file passes many variables through as `${VAR:-}` and an empty string there means "not
 * configured", not "configured to nothing".
 *
 * Kept as a small bound class so tests can describe an environment without mutating the real
 * process environment.
 */
class EnvironmentSource
{
    public function value(string $name): ?string
    {
        // The raw repository value, not Env::get(): that one turns "false" into false and
        // "null" into null, and an explicit `RUSTDESK_AUTO_REGISTER=false` is still a value
        // the operator set.
        $value = Env::getRepository()->get($name);

        if (! is_string($value)) {
            return null;
        }

        $value = trim($value);

        return $value === '' || strtolower($value) === 'null' || strtolower($value) === '(null)' ? null : $value;
    }

    public function isSet(string $name): bool
    {
        return $this->value($name) !== null;
    }
}
