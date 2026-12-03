<script setup>
import { computed, ref, watch } from "vue";
import axios from "axios";
import dayjs from "dayjs";
import { useDomainRoutes } from "@/Composables/useDomainRoutes";
import { useHelpers } from "@/Composables/useHelpers";
import { usePermissionsV2 } from "@/Composables/usePermissionV2";
import { useWalletQuery } from "../../composables/useWalletQuery";

/**
 * "Where does this come from?" for one balance on Where money is: the parts that add up to it
 * (Opening + Cash sales + ... = Expected for the drawer; each kind of line plus card and bank
 * sales for a channel), and the lines behind them with who added each and when. Exact figures
 * from the server (BalanceBreakdown), no AI.
 */
const props = defineProps({
    /** "drawer" or "channel:{id}"; null closes the panel. */
    place: { type: String, default: null },
    /** The name shown before the figures load. */
    placeName: { type: String, default: "" },
    activeLocation: { type: Object, default: null },
});
const emit = defineEmits(["close"]);

const { getRoute } = useDomainRoutes();
const { formattedTotal } = useHelpers();
const { hasPermission } = usePermissionsV2();
const { locationId, visit } = useWalletQuery(() => props.activeLocation);

const money = (v) => formattedTotal(Number(v) || 0);
const when = (iso) => (iso ? dayjs(iso).format("MMM D, h:mm A") : "");

const loading = ref(false);
const error = ref(null);
const data = ref(null);
const openStep = ref([]);

async function load(place) {
    data.value = null;
    error.value = null;
    openStep.value = [];
    if (!place) return;
    loading.value = true;
    try {
        const res = await axios.get(getRoute("wallet.balances.breakdown"), {
            params: { place, location_id: locationId.value ?? undefined },
        });
        // Ignore an answer for a place the user already left.
        if (props.place === place) data.value = res.data;
    } catch (e) {
        if (props.place === place) error.value = e?.response?.status === 403 ? "You can't see how this balance is reached." : "Couldn't load the breakdown. Try again.";
    } finally {
        if (props.place === place) loading.value = false;
    }
}
watch(() => props.place, load, { immediate: true });

const isDrawer = computed(() => data.value?.place === "drawer");
const steps = computed(() => data.value?.steps ?? []);
const hasDetail = (step) => (step.lines?.length ?? 0) > 0 || (step.by_cashier?.length ?? 0) > 0;
const title = computed(() => `Where ${data.value?.name ?? props.placeName ?? "this balance"} comes from`);

function openCashInOut() {
    emit("close");
    visit("wallet.cash-in-out");
}
</script>

<template>
    <a-drawer
        :visible="!!place"
        :title="title"
        placement="right"
        :width="560"
        destroy-on-close
        data-testid="balance-breakdown"
        @close="emit('close')"
    >
        <div v-if="loading" class="py-10 text-center"><a-spin /></div>
        <a-alert v-else-if="error" type="error" :message="error" show-icon />
        <div v-else-if="data" class="flex flex-col gap-5 text-sm">
            <p class="m-0 text-gray-600">
                <template v-if="isDrawer">
                    What should be in the drawer now ({{ dayjs(data.date).format("MMM D") }}): it starts at the opening, cash sales and
                    cash put in add to it, cash taken out and expenses take from it.
                </template>
                <template v-else>
                    Everything ever recorded on this channel, added up. Open a part to see what's in it.
                </template>
            </p>

            <!-- The sum, part by part, ending at the balance shown on the page. -->
            <section class="rounded-lg border border-gray-200" data-testid="breakdown-steps">
                <a-collapse v-model:activeKey="openStep" :bordered="false" ghost>
                    <a-collapse-panel
                        v-for="(step, i) in steps"
                        :key="step.key"
                        :show-arrow="hasDetail(step)"
                        :collapsible="hasDetail(step) ? undefined : 'disabled'"
                        :data-testid="`breakdown-step-${step.key}`"
                    >
                        <template #header>
                            <div class="flex w-full items-baseline justify-between gap-3">
                                <span class="text-gray-800">
                                    <span class="mr-1 inline-block w-3 font-mono text-gray-500">{{ i === 0 && step.sign > 0 ? "" : step.sign > 0 ? "+" : "−" }}</span>
                                    <a-tooltip :title="step.hint">
                                        <span class="cursor-help underline decoration-dotted">{{ step.label }}</span>
                                    </a-tooltip>
                                    <span v-if="step.count" class="ml-1 text-xs text-gray-500">· {{ step.count }} {{ step.count === 1 ? "line" : "lines" }}</span>
                                    <span v-if="step.by" class="ml-1 text-xs text-gray-500">· set by {{ step.by }}<template v-if="step.at">, {{ when(step.at) }}</template></span>
                                </span>
                                <span class="font-mono tabular-nums" :class="step.sign < 0 && step.amount ? 'text-red-700' : 'text-gray-900'" :data-testid="`breakdown-step-amount-${step.key}`">
                                    {{ step.sign < 0 && step.amount ? "−" : "" }}{{ money(step.amount) }}
                                </span>
                            </div>
                        </template>

                        <!-- Cash sales: by cashier. -->
                        <div v-if="step.by_cashier?.length" class="flex flex-col">
                            <div v-for="c in step.by_cashier" :key="c.name" class="flex justify-between gap-3 border-b border-gray-100 py-1">
                                <span>{{ c.name }} <span class="text-xs text-gray-500">· {{ c.count }} {{ c.count === 1 ? "sale" : "sales" }}</span></span>
                                <span class="font-mono tabular-nums">{{ money(c.amount) }}</span>
                            </div>
                        </div>
                        <!-- Cash in & out lines: what, who, when. -->
                        <div v-if="step.lines?.length" class="flex flex-col">
                            <div v-for="(line, j) in step.lines" :key="j" class="flex justify-between gap-3 border-b border-gray-100 py-1" :data-testid="`breakdown-line-${step.key}`">
                                <span class="min-w-0">
                                    <span class="text-gray-800">{{ line.what }}</span>
                                    <span class="block text-xs text-gray-500">
                                        {{ when(line.at) }}<template v-if="line.by"> · by {{ line.by }}</template>
                                    </span>
                                    <span v-if="line.note" class="block text-xs italic text-gray-500">“{{ line.note }}”</span>
                                </span>
                                <span class="whitespace-nowrap font-mono tabular-nums">{{ money(line.amount) }}</span>
                            </div>
                            <p v-if="step.count > step.lines.length" class="m-0 pt-1 text-xs text-gray-500">
                                And {{ step.count - step.lines.length }} more: see Cash in &amp; out.
                            </p>
                        </div>
                    </a-collapse-panel>
                </a-collapse>
                <div class="flex items-baseline justify-between gap-3 border-t border-gray-200 bg-gray-50 px-4 py-2 font-semibold">
                    <span><span class="mr-1 inline-block w-3 font-mono text-gray-500">=</span>{{ isDrawer ? "Expected in the drawer" : "Balance" }}</span>
                    <span class="font-mono tabular-nums" :class="data.balance < 0 ? 'text-red-700' : 'text-gray-900'" data-testid="breakdown-balance">{{ money(data.balance) }}</span>
                </div>
            </section>
            <p v-if="!steps.length" class="m-0 text-gray-500">Nothing has been recorded here yet.</p>

            <ul v-if="data.notes?.length" class="m-0 list-disc space-y-1 pl-5 text-xs text-gray-500">
                <li v-for="(n, i) in data.notes" :key="i">{{ n }}</li>
            </ul>

            <!-- A channel: its last correction and latest lines. -->
            <section v-if="data.last_correction" class="rounded-lg border border-amber-200 bg-amber-50 px-3 py-2" data-testid="breakdown-last-correction">
                <div class="text-xs font-medium uppercase text-amber-800">Last correction</div>
                <div class="text-gray-800">
                    {{ data.last_correction.direction === "in" ? "+" : "−" }}{{ money(data.last_correction.amount) }}
                    on {{ when(data.last_correction.at) }}<template v-if="data.last_correction.by"> by {{ data.last_correction.by }}</template>
                </div>
                <div v-if="data.last_correction.note" class="text-xs italic text-gray-600">“{{ data.last_correction.note }}”</div>
            </section>

            <section v-if="data.recent?.length" data-testid="breakdown-recent">
                <div class="mb-1 text-xs font-medium uppercase text-gray-500">Latest on this channel</div>
                <div v-for="(line, j) in data.recent" :key="j" class="flex justify-between gap-3 border-b border-gray-100 py-1">
                    <span class="min-w-0">
                        <span class="text-gray-800">{{ line.what }}</span>
                        <span class="block text-xs text-gray-500">{{ when(line.at) }}<template v-if="line.by"> · by {{ line.by }}</template></span>
                        <span v-if="line.note" class="block text-xs italic text-gray-500">“{{ line.note }}”</span>
                    </span>
                    <span class="whitespace-nowrap font-mono tabular-nums" :class="line.direction === 'out' ? 'text-red-700' : 'text-gray-900'">
                        {{ line.direction === "out" ? "−" : "+" }}{{ money(line.amount) }}
                    </span>
                </div>
            </section>

            <p v-if="!isDrawer" class="m-0 text-xs text-gray-500">
                Doesn't match the channel's app or bank statement? Use "Set actual" to record the difference as a correction.
            </p>
            <a-button v-if="hasPermission('wallet-cash-ledger.index')" type="link" class="h-auto self-start !px-0" @click="openCashInOut">
                See every line in Cash in &amp; out
            </a-button>
        </div>
    </a-drawer>
</template>
