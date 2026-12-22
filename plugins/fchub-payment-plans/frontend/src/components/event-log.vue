<script setup lang="ts">
import type { ScheduleEvent } from "@/api/schemas";
import { getAppContext } from "@/app/context";
import { formatEventLabel, formatShortDateTime } from "@/app/formatters";

defineProps<{
	events: ScheduleEvent[];
}>();

const context = getAppContext();
const locale = context.locale.replace("_", "-");
const timeZone = context.siteTimezone || undefined;
</script>

<template>
	<p v-if="events.length === 0" class="pp-empty-note">No activity recorded yet.</p>
	<ul v-else class="pp-timeline">
		<li v-for="(event, index) in events" :key="event.id ?? index" class="pp-timeline__item">
			<div class="pp-timeline__top">
				<strong>{{ formatEventLabel(event.event_type) }}</strong>
				<time>{{ formatShortDateTime(event.created_at_gmt, locale, timeZone) }}</time>
			</div>
			<p v-if="event.message">{{ event.message }}</p>
		</li>
	</ul>
</template>
