<?php

declare(strict_types=1);

namespace Stride\Async;

use RuntimeException;
use Throwable;
use WeakReference;

/**
 * Cooperative cancellation signal shared across parent and child tasks.
 */
final class CancellationToken
{
    public const CONTEXT_KEY = 'cancellation_token';

    private bool $cancelled = false;
    private ?string $reason = null;

    /** @var list<callable(string|null): void> */
    private array $listeners = [];

    public static function current(): ?self
    {
        if (!class_exists(Context::class, false)) {
            return null;
        }

        $token = Context::getLocal(self::CONTEXT_KEY);

        return $token instanceof self ? $token : null;
    }

    public function isCancelled(): bool
    {
        return $this->cancelled;
    }

    public function reason(): ?string
    {
        return $this->reason;
    }

    public function cancel(?string $reason = null): void
    {
        if ($this->cancelled) {
            return;
        }

        $this->cancelled = true;
        $this->reason = $reason;
        $listeners = $this->listeners;
        $this->listeners = [];
        $firstError = null;

        foreach ($listeners as $listener) {
            try {
                $listener($reason);
            } catch (Throwable $error) {
                $firstError ??= $error;
            }
        }

        if ($firstError !== null) {
            throw $firstError;
        }
    }

    /** @param callable(string|null): void $listener */
    public function onCancel(callable $listener): void
    {
        if ($this->cancelled) {
            $listener($this->reason);

            return;
        }

        $this->listeners[] = $listener;
    }

    public function throwIfCancelled(): void
    {
        if (!$this->cancelled) {
            return;
        }

        $message = $this->reason !== null && $this->reason !== ''
            ? 'Operation cancelled: ' . $this->reason
            : 'Operation cancelled.';

        throw new RuntimeException($message);
    }

    /** Creates a child token cancelled when this parent token is cancelled. */
    public function child(): self
    {
        $child = new self();
        // weak reference lets short-lived child scopes be collected while parent lives on
        $ref = WeakReference::create($child);
        $this->onCancel(static function (?string $reason) use ($ref): void {
            $ref->get()?->cancel($reason);
        });

        return $child;
    }
}
