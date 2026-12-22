<script setup lang="ts">
import { computed } from "vue";

import { formatStatusLabel } from "@/app/formatters";

const props = defineProps<{
	status: string;
}>();

const palette: Record<string, "success" | "info" | "warning" | "danger"> = {
	paid: "success",
	canceled: "info",
	expired: "danger",
	failed: "danger",
	retry_scheduled: "warning",
	manual_required: "warning",
	auto_scheduled: "info",
	due: "warning",
	overdue: "danger",
	pending: "info",
};

const label = computed(() => formatStatusLabel(props.status));
</script>

<template>
	<el-tag :type="palette[props.status] ?? 'info'" effect="light" class="pp-status-tag">
		{{ label }}
	</el-tag>
</template>
