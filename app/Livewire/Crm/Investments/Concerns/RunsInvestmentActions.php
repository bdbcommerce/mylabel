<?php

namespace App\Livewire\Crm\Investments\Concerns;

use App\Services\Documents\TransitionNotAllowed;
use Closure;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Validation\ValidationException;

/**
 * Shared by the S12b screens (spec §1, §4): anyone without investments.view gets 404 (never confirm a record exists);
 * a command runs through its S12b service, which authorises and re-checks under lock. For x-crm.confirm-modal a
 * returned string is shown in the dialog (it stays open), null closes it; a validation error goes to the field.
 */
trait RunsInvestmentActions
{
    public ?string $notice = null;

    /** A refusal of the last command, shown as role=alert next to the notice (buttons without a dialog too). */
    public ?string $actionError = null;

    protected function guardInvestments(): void
    {
        abort_unless(auth()->user()?->can('investments.view'), 404);
    }

    /**
     * @param  Closure(): (string|null|void)  $action  returns the success notice (or nothing)
     */
    protected function attempt(Closure $action): ?string
    {
        $this->resetErrorBag();

        try {
            $result = $action();
        } catch (TransitionNotAllowed $exception) {
            if ($exception->field !== null) {
                $this->addError($exception->field, $exception->getMessage());
            }

            return $this->refused($exception->getMessage());
        } catch (ValidationException $exception) {
            foreach ($exception->errors() as $field => $messages) {
                $this->addError($field, $messages[0]);
            }

            return $this->refused((string) collect($exception->errors())->flatten()->first());
        } catch (AuthorizationException $exception) {
            abort($exception->status() ?? 403);
        }

        $this->actionError = null;
        $this->notice = is_string($result) ? $result : $this->notice;
        $this->afterInvestmentAction();

        return null;
    }

    private function refused(string $message): string
    {
        $this->notice = null;
        $this->actionError = $message;

        return $message;
    }

    protected function afterInvestmentAction(): void {}
}
