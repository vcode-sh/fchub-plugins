<script setup lang="ts">
import { Alert, Badge, EmptyState, Section } from "@fluent-cart/ui";
import { computed, onBeforeUnmount, onMounted, ref, watch } from "@fluent-cart/vue";

import { fetchSchedules } from "@/api/schedules";
import type { Schedule, ScheduleCounts, SchedulePagination } from "@/api/schemas";
import { getAppContext } from "@/app/context";
import {
	formatCollectionEngine,
	formatGateway,
	formatShortDate,
	formatStatusLabel,
	isFinalStatus,
	needsAttentionStatus,
	scheduleRef,
	scheduleTitle,
} from "@/app/formatters";
import { formatMoney } from "@/app/intl";
import PaymentPlansSpaNav from "@/spa/PaymentPlansSpaNav.vue";
import { statusBadgeType, useSpaRouter } from "@/spa/spa-runtime";

type FilterKey = "all" | "attention" | "active" | "paid" | "closed";

const VALID_FILTERS = new Set<FilterKey>(["all", "attention", "active", "paid", "closed"]);
const PER_PAGE = 25;

const spaRouter = useSpaRouter();
const locale = getAppContext().locale.replace("_", "-");

function parseFilter(raw: unknown): FilterKey {
	const value = Array.isArray(raw) ? raw[0] : raw;
	if (typeof value === "string" && VALID_FILTERS.has(value as FilterKey)) {
		return value as FilterKey;
	}
	return "all";
}

function parseSearch(raw: unknown): string {
	const value = Array.isArray(raw) ? raw[0] : raw;
	return typeof value === "string" ? value : "";
}

function parsePage(raw: unknown): number {
	const value = Array.isArray(raw) ? raw[0] : raw;
	const parsed = Number.parseInt(String(value ?? "1"), 10);
	return Number.isFinite(parsed) && parsed > 0 ? parsed : 1;
}

const initialQuery = spaRouter.getRoute()?.query ?? {};
const filter = ref<FilterKey>(parseFilter(initialQuery.status));
const search = ref<string>(parseSearch(initialQuery.search));
const page = ref<number>(parsePage(initialQuery.page));

const rows = ref<Schedule[]>([]);
const pagination = ref<SchedulePagination>({
	page: 1,
	per_page: PER_PAGE,
	total: 0,
	total_pages: 1,
});
const counts = ref<ScheduleCounts>({ all: 0, attention: 0, active: 0, paid: 0, closed: 0 });
const loading = ref(true);
const error = ref("");

let searchTimer: ReturnType<typeof setTimeout> | null = null;
let refreshSeq = 0;

const filters: Array<{ key: FilterKey; label: string }> = [
	{ key: "all", label: "All" },
	{ key: "attention", label: "Needs attention" },
	{ key: "active", label: "Active" },
	{ key: "paid", label: "Paid" },
	{ key: "closed", label: "Canceled" },
];

const hasActiveFilters = computed(() => filter.value !== "all" || search.value.trim() !== "");

function filterCount(key: FilterKey): number {
	return counts.value[key] ?? 0;
}

function money(amount: unknown, currency: unknown): string {
	return formatMoney(Number(amount ?? 0), String(currency ?? "EUR"), locale);
}

function buildQuery(): Record<string, string> {
	const query: Record<string, string> = {};
	if (filter.value !== "all") {
		query.status = filter.value;
	}
	const trimmed = search.value.trim();
	if (trimmed !== "") {
		query.search = trimmed;
	}
	if (page.value > 1) {
		query.page = String(page.value);
	}
	return query;
}

async function refresh(): Promise<void> {
	const seq = ++refreshSeq;
	loading.value = true;
	error.value = "";

	try {
		const payload = await fetchSchedules({
			page: page.value,
			perPage: PER_PAGE,
			status: filter.value,
			search: search.value.trim(),
		});
		if (seq !== refreshSeq) {
			return;
		}
		const loaded = Array.isArray(payload.schedules) ? payload.schedules : [];
		rows.value = loaded;
		pagination.value = payload.pagination ?? {
			page: page.value,
			per_page: PER_PAGE,
			total: loaded.length,
			total_pages: 1,
		};
		counts.value = payload.counts ?? {
			all: loaded.length,
			attention: loaded.filter((item) => needsAttentionStatus(item.status)).length,
			active: loaded.filter((item) => !isFinalStatus(item.status)).length,
			paid: loaded.filter((item) => item.status === "paid").length,
			closed: loaded.filter((item) => item.status === "canceled" || item.status === "expired").length,
		};
	} catch (err: unknown) {
		if (seq !== refreshSeq) {
			return;
		}
		error.value = err instanceof Error ? err.message : "Could not load schedules.";
	} finally {
		if (seq === refreshSeq) {
			loading.value = false;
		}
	}
}

function syncUrlAndLoad(): void {
	spaRouter.replace({ path: "/payment-plans/schedules", query: buildQuery() });
	void refresh();
}

function selectFilter(next: FilterKey): void {
	if (filter.value === next) {
		return;
	}
	filter.value = next;
	page.value = 1;
	syncUrlAndLoad();
}

function onSearchInput(event: Event): void {
	const target = event.target;
	search.value = target instanceof HTMLInputElement ? target.value : "";
	page.value = 1;

	if (searchTimer !== null) {
		clearTimeout(searchTimer);
	}
	searchTimer = setTimeout(() => {
		searchTimer = null;
		syncUrlAndLoad();
	}, 250);
}

function clearSearch(): void {
	if (searchTimer !== null) {
		clearTimeout(searchTimer);
		searchTimer = null;
	}
	search.value = "";
	page.value = 1;
	syncUrlAndLoad();
}

function goToPage(nextPage: number): void {
	const clamped = Math.max(1, Math.min(pagination.value.total_pages || 1, nextPage));
	if (clamped === page.value) {
		return;
	}
	page.value = clamped;
	syncUrlAndLoad();
}

function openSchedule(uuid: string): void {
	spaRouter.push(`/payment-plans/schedules/${uuid}`);
}

watch(
	() => spaRouter.getRoute()?.query,
	(query) => {
		if (!query) {
			return;
		}
		const nextFilter = parseFilter(query.status);
		const nextSearch = parseSearch(query.search);
		const nextPage = parsePage(query.page);
		if (nextFilter === filter.value && nextSearch === search.value && nextPage === page.value) {
			return;
		}
		filter.value = nextFilter;
		search.value = nextSearch;
		page.value = nextPage;
		void refresh();
	},
);

onMounted(() => {
	void refresh();
});

onBeforeUnmount(() => {
	if (searchTimer !== null) {
		clearTimeout(searchTimer);
	}
});
</script>

<template>
	<div id="fchub-payment-plans-admin" class="pp-spa-root fct-layout-width">
		<PaymentPlansSpaNav active-tab="schedules" />
		<div class="pp-page">
			<Alert v-if="error" type="error" :content="error" />

			<Section flush divided>
				<template #title>
					<div class="pp-filter-pills" role="tablist" aria-label="Filter schedules">
						<button
							v-for="item in filters"
							:key="item.key"
							type="button"
							role="tab"
							:aria-selected="filter === item.key"
							class="pp-filter-pill"
							:class="{ 'is-active': filter === item.key }"
							@click="selectFilter(item.key)"
						>
							{{ item.label }} ({{ filterCount(item.key) }})
						</button>
					</div>
				</template>

				<template #actions>
					<div class="pp-inline-actions">
						<div class="pp-search-bar">
							<input
								type="search"
								class="pp-control pp-search-input"
								placeholder="Search email, product, order, or #id…"
								aria-label="Search schedules"
								:value="search"
								@input="onSearchInput"
							/>
							<button
								v-if="search"
								type="button"
								class="pp-search-clear"
								aria-label="Clear search"
								@click="clearSearch"
							>
								×
							</button>
						</div>
						<el-button :loading="loading" @click="refresh">Refresh</el-button>
					</div>
				</template>

				<div v-if="loading && rows.length === 0" class="pp-loading-block">
					Loading schedules…
				</div>

				<EmptyState
					v-else-if="rows.length === 0"
					size="sm"
					:variant="hasActiveFilters ? 'no-results' : 'empty'"
					:title="hasActiveFilters ? 'No matching schedules' : 'No payment plan schedules yet'"
					:text="hasActiveFilters ? 'Try changing or clearing your filters.' : 'Enable a payment plan on a FluentCart product to start collecting deposits.'"
				>
					<template v-if="!hasActiveFilters && counts.all === 0" #actions>
						<el-button type="primary" @click="spaRouter.push('/products')">
							Open products
						</el-button>
					</template>
				</EmptyState>

				<div v-else class="pp-table-wrap">
					<table class="pp-clean-table">
						<thead>
							<tr>
								<th>Schedule</th>
								<th>Status</th>
								<th>Deposit</th>
								<th>Balance</th>
								<th>Due date</th>
								<th>Collection</th>
								<th></th>
							</tr>
						</thead>
						<tbody>
							<tr v-for="row in rows" :key="row.uuid">
								<td>
									<button type="button" class="pp-row-primary pp-row-primary--button" @click="openSchedule(row.uuid)">
										<span class="pp-row-title">{{ scheduleTitle(row) }}</span>
										<span class="pp-row-meta">{{ scheduleRef(row) }}<template v-if="row.customer_name"> · {{ row.customer_name }}</template><template v-if="row.customer_email"> · {{ row.customer_email }}</template></span>
									</button>
								</td>
								<td class="pp-cell-nowrap">
									<Badge :type="statusBadgeType(row.status)" :text="formatStatusLabel(row.status)" />
								</td>
								<td class="pp-cell-nowrap">
									{{ money(row.deposit_amount, row.currency) }}
								</td>
								<td class="pp-cell-nowrap">
									<span class="pp-cell-strong">{{ money(row.balance_amount, row.currency) }}</span>
								</td>
								<td class="pp-cell-nowrap">
									{{ formatShortDate(row.due_at_local || row.due_at_gmt, locale) }}
								</td>
								<td class="pp-cell-nowrap">
									<span>{{ formatGateway(row.payment_method) }}</span>
									<span class="pp-row-meta">{{ formatCollectionEngine(row.collection_engine) }}</span>
								</td>
								<td class="pp-cell-nowrap pp-cell-right">
									<button type="button" class="pp-link pp-link--button" @click="openSchedule(row.uuid)">
										Details →
									</button>
								</td>
							</tr>
						</tbody>
					</table>
				</div>

				<template v-if="rows.length > 0 && pagination.total_pages > 1" #footer>
					<nav class="pp-pagination pp-pagination--flush" aria-label="Schedules pagination">
						<el-button :disabled="page <= 1 || loading" @click="goToPage(page - 1)">
							Previous
						</el-button>
						<span class="pp-pagination__status">
							Page {{ pagination.page }} of {{ pagination.total_pages }}
						</span>
						<el-button :disabled="page >= pagination.total_pages || loading" @click="goToPage(page + 1)">
							Next
						</el-button>
					</nav>
				</template>
			</Section>
		</div>
	</div>
</template>
