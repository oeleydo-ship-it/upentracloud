/**
 * "Confirm it's you" for root-level tools. The server answers 423 `{confirm: true}` (JSON) or
 * a `confirm_identity` error (Inertia) when the user hasn't confirmed in the last 15 minutes.
 * The dialog mounted by <StepUpProvider> registers itself here; callers await
 * `confirmIdentity()` and retry once when it resolves true.
 */
type Confirmer = () => Promise<boolean>;

let confirmer: Confirmer | null = null;

export function registerStepUp(fn: Confirmer | null): void {
    confirmer = fn;
}

/** Opens the dialog; true once confirmed, false if cancelled (or no dialog is mounted). */
export function confirmIdentity(): Promise<boolean> {
    return confirmer ? confirmer() : Promise.resolve(false);
}

export function needsStepUp(status: number, data: unknown): boolean {
    return (
        status === 423 &&
        typeof data === 'object' &&
        data !== null &&
        (data as { confirm?: unknown }).confirm === true
    );
}
