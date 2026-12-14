<?php

namespace App\Support;

use App\Models\AccessRule;
use App\Models\ControlRole;

/**
 * The outcome of evaluating the access rules for one (user, device) pair.
 *
 * The console tester and the session enforcement path both receive this object from the same
 * AccessRuleService::evaluate() call, which is what makes the tester's answer trustworthy: it is
 * the decision the server would act on, not a second implementation of the rules.
 */
final readonly class AccessDecision
{
    public function __construct(
        public bool $allowed,
        public ?AccessRule $matchedRule,
        public string $reason,
        public string $subjectLabel,
        public string $targetLabel,
        public bool $unattributed = false,
    ) {}

    /**
     * A rule matched and decided the outcome.
     */
    public static function byRule(AccessRule $rule, string $subjectLabel, string $targetLabel): self
    {
        $action = $rule->isAllow() ? 'allowed' : 'denied';

        return new self(
            allowed: $rule->isAllow(),
            matchedRule: $rule,
            reason: sprintf('Rule "%s" (priority %d) %s this connection.', $rule->name, $rule->priority, $action),
            subjectLabel: $subjectLabel,
            targetLabel: $targetLabel,
        );
    }

    /**
     * No enabled rule matched, so the configured default action decided.
     */
    public static function byDefaultAction(string $defaultAction, string $subjectLabel, string $targetLabel): self
    {
        $allowed = $defaultAction === AccessRule::ACTION_ALLOW;

        return new self(
            allowed: $allowed,
            matchedRule: null,
            reason: sprintf(
                'No rule matched, so the default action (%s) applies.',
                $allowed ? 'allow' : 'deny',
            ),
            subjectLabel: $subjectLabel,
            targetLabel: $targetLabel,
        );
    }

    /**
     * The connecting account could not be resolved, so subject-scoped rules cannot be consulted.
     *
     * Treated as "not denied": an unattributable session is not proof of a violation and, with a
     * deny-by-default policy, kicking every unattributed session would take the fleet offline.
     * The enforcement path records the event and leaves the session alone; see docs/access-rules.md.
     */
    public static function unattributed(string $subjectLabel, string $targetLabel): self
    {
        return new self(
            allowed: true,
            matchedRule: null,
            reason: 'The connecting account could not be resolved, so no rule was applied (not denied).',
            subjectLabel: $subjectLabel,
            targetLabel: $targetLabel,
            unattributed: true,
        );
    }

    /**
     * True when no rule decided the outcome (default action or no attribution).
     */
    public function viaDefault(): bool
    {
        return $this->matchedRule === null;
    }

    public function controlRole(): ?ControlRole
    {
        return $this->matchedRule?->controlRole;
    }

    /**
     * The tester's JSON body. Deliberately flat and fully escaped by the client-side renderer;
     * the rule labels come from the database, so nothing here is HTML.
     *
     * @return array<string, mixed>
     */
    public function toArray(): array
    {
        $rule = $this->matchedRule;

        return [
            'allowed' => $this->allowed,
            'unattributed' => $this->unattributed,
            'reason' => $this->reason,
            'subject' => $this->subjectLabel,
            'target' => $this->targetLabel,
            'rule' => $rule === null ? null : [
                'id' => $rule->id,
                'name' => $rule->name,
                'action' => $rule->action,
                'priority' => $rule->priority,
                'enabled' => (bool) $rule->enabled,
                'control_role' => $rule->controlRole?->name,
            ],
            'control_role_enforced' => ControlRole::ENFORCED,
        ];
    }
}
