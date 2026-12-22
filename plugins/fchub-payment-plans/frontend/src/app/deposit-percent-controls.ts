export const MIN_DEPOSIT_PERCENT = 1;
export const MAX_DEPOSIT_PERCENT = 99;
export const DEFAULT_DEPOSIT_PERCENT = 50;

export function normaliseDepositPercent(value: unknown, fallback = DEFAULT_DEPOSIT_PERCENT): number {
	if (typeof value === "string" && value.trim() === "") {
		return fallback;
	}

	const parsed = Number(value);
	const integer = Number.isFinite(parsed) ? Math.round(parsed) : fallback;

	return Math.max(MIN_DEPOSIT_PERCENT, Math.min(MAX_DEPOSIT_PERCENT, integer));
}
