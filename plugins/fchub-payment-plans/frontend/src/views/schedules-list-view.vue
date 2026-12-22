<script setup lang="ts">
import { computed, onBeforeUnmount, onMounted, ref, watch } from "vue";
import { RouterLink, useRoute, useRouter } from "vue-router";

import StatusBadge from "@/components/status-badge.vue";
import { getAppContext } from "@/app/context";
import { fluentCartProductsUrl } from "@/app/fluentcart-links";
import {
	formatCollectionEngine,
	formatGateway,
	formatShortDate,
	scheduleRef,
	scheduleTitle,
} from "@/app/formatters";
import { formatMoney } from "@/app/intl";
import { scheduleStore } from "@/stores/schedule-store";

type FilterKey = "all" | "attention" | "active" | "paid" | "closed";

const VALID_FILTERS = new Set<FilterKey>(["all", "attention", "active", "paid", "closed"]);
const PER_PAGE = 25;

const route = useRoute();
const router = useRouter();
const locale = getAppContext().locale.replace("_", "-");
const productsUrl = fluentCartProductsUrl();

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

const filter = ref<FilterKey>(parseFilter(route.query.status));
const search = ref<string>(parseSearch(route.query.search));
const page = ref<number>(parsePage(route.query.page));

let searchTimer: ReturnType<typeof setTimeout> | null = null;
let syncingFromRoute = false;

const filters: Array<{ key: FilterKey; label: string }> = [
	{ key: "all", label: "All" },
	{ key: "attention", label: "Needs attention" },
	{ key: "active", label: "Active" },
	{ key: "paid", label: "Paid" },
	{ key: "closed", label: "Canceled" },
];

const rows = computed(() => scheduleStore.state.items);
const pagination = computed(() => scheduleStore.state.pagination);
const counts = computed(() => scheduleStore.state.counts);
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

async function syncUrlAndLoad(): Promise<void> {
	const nextQuery = buildQuery();
	const currentQuery = {
		...(route.query.status ? { status: parseFilter(route.query.status) } : {}),
		...(route.query.search ? { search: parseSearch(route.query.search).trim() } : {}),
		...(parsePage(route.query.page) > 1 ? { page: String(parsePage(route.query.page)) } : {}),
	};

	if (JSON.stringify(nextQuery) !== JSON.stringify(currentQuery)) {
		await router.replace({ query: nextQuery });
	}

	await scheduleStore.loadList({
		page: page.value,
		perPage: PER_PAGE,
		status: filter.value,
		search: search.value.trim(),
	});
}

function selectFilter(next: FilterKey): void {
	if (filter.value === next) {
		return;
	}
	filter.value = next;
	page.value = 1;
	void syncUrlAndLoad();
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
		void syncUrlAndLoad();
	}, 250);
}

function clearSearch(): void {
	if (searchTimer !== null) {
		clearTimeout(searchTimer);
		searchTimer = null;
	}
	search.value = "";
	page.value = 1;
	void syncUrlAndLoad();
}

function goToPage(nextPage: number): void {
	const clamped = Math.max(1, Math.min(pagination.value.total_pages || 1, nextPage));
	if (clamped === page.value) {
		return;
	}
	page.value = clamped;
	void syncUrlAndLoad();
}

async function refresh(): Promise<void> {
	await scheduleStore.loadList({
		page: page.value,
		perPage: PER_PAGE,
		status: filter.value,
		search: search.value.trim(),
	});
}

watch(
	() => route.query,
	(query) => {
		const nextFilter = parseFilter(query.status);
		const nextSearch = parseSearch(query.search);
		const nextPage = parsePage(query.page);

		if (
			nextFilter === filter.value &&
			nextSearch === search.value &&
			nextPage === page.value
		) {
			return;
		}

		syncingFromRoute = true;
		filter.value = nextFilter;
		search.value = nextSearch;
		page.value = nextPage;
		syncingFromRoute = false;

		void refresh();
	},
);

onMounted(async () => {
	if (!syncingFromRoute) {
		await refresh();
	}
});

onBeforeUnmount(() => {
	if (searchTimer !== null) {
		clearTimeout(searchTimer);
	}
});
</script>

<template>
	<div class="pp-page">
		<el-alert v-if="scheduleStore.state.error" type="error" :title="scheduleStore.state.error" show-icon class="pp-alert" />

		<section class="pp-card">
			<div class="pp-card__header pp-card__header--wrap">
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
					<el-button :loading="scheduleStore.state.loadingList" @click="refresh">Refresh</el-button>
				</div>
			</div>

			<div v-if="scheduleStore.state.loadingList && rows.length === 0" class="pp-loading-block">
				Loading schedules…
			</div>

			<div v-else-if="rows.length === 0" class="pp-empty-inline">
				<p v-if="!hasActiveFilters && counts.all === 0">
					No payment plan schedules yet. Enable a payment plan on a FluentCart product to start collecting deposits.
				</p>
				<p v-else>No schedules match this filter.</p>
				<a v-if="!hasActiveFilters && counts.all === 0" class="pp-native-button pp-native-button--primary" :href="productsUrl">
					Open products
				</a>
			</div>

			<template v-else>
				<div class="pp-table-wrap">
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
									<RouterLink class="pp-row-primary" :to="`/schedules/${row.uuid}`">
										<span class="pp-row-title">{{ scheduleTitle(row) }}</span>
										<span class="pp-row-meta">{{ scheduleRef(row) }}<template v-if="row.customer_name"> · {{ row.customer_name }}</template><template v-if="row.customer_email"> · {{ row.customer_email }}</template></span>
									</RouterLink>
								</td>
								<td class="pp-cell-nowrap">
									<StatusBadge :status="row.status" />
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
									<RouterLink class="pp-link" :to="`/schedules/${row.uuid}`">Details →</RouterLink>
								</td>
							</tr>
						</tbody>
					</table>
				</div>

				<nav v-if="pagination.total_pages > 1" class="pp-pagination" aria-label="Schedules pagination">
					<el-button :disabled="page <= 1 || scheduleStore.state.loadingList" @click="goToPage(page - 1)">
						Previous
					</el-button>
					<span class="pp-pagination__status">
						Page {{ pagination.page }} of {{ pagination.total_pages }}
					</span>
					<el-button
						:disabled="page >= pagination.total_pages || scheduleStore.state.loadingList"
						@click="goToPage(page + 1)"
					>
						Next
					</el-button>
				</nav>
			</template>
		</section>
	</div>
</template>
