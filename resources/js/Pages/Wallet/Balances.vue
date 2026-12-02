<script setup>
import { computed } from "vue";
import { usePermissionsV2 } from "@/Composables/usePermissionV2";
import WalletLayout from "./components/WalletLayout.vue";
import BalanceCards from "./components/balances/BalanceCards.vue";
import AllStoresTable from "./components/balances/AllStoresTable.vue";
import ExplainButton from "@/Pages/Finance/components/ExplainButton.vue";
import { useWalletQuery } from "./composables/useWalletQuery";

/**
 * Where money is: how much is where now: the cash drawer and each payment channel (GCash, bank,
 * card terminal), and every store for owners. The channels themselves are set up on Payment channels (its own tab).
 * Every peso in and out is on Cash in & out (All places).
 */
const props = defineProps({
    tab: { type: String, default: "balances" },
    canSeeBalances: { type: Boolean, default: false },
    drawerExpected: { type: Number, default: null },
    moneyByPlace: { type: Object, default: null },
    channelBalances: { type: Array, default: () => [] },
    todayIsClosed: { type: Boolean, default: false },
    /** Owners and admins: every store side by side. */
    canSeeAllStores: { type: Boolean, default: false },
    allStores: { type: Object, default: null },
    activeLocation: { type: Object, default: null },
    /** "Explain where my money is": an AI key is set up and the user may ask. */
    aiEnabled: { type: Boolean, default: false },
    canExplainDrawer: { type: Boolean, default: false },
});

const { hasPermission } = usePermissionsV2();
const { locationId, visit } = useWalletQuery(() => props.activeLocation);

const tabs = computed(() => [
    ...(props.canSeeBalances ? [{ key: "balances", label: "Balances" }] : []),
    ...(props.canSeeAllStores ? [{ key: "stores", label: "All stores" }] : []),
]);

function openTab(key) {
    visit("wallet.balances", { tab: key === "balances" ? undefined : key });
}
</script>

<template>
    <WalletLayout title="Where money is" active="balances" :active-location="activeLocation">
        <div v-if="tabs.length > 1 || (canExplainDrawer && canSeeBalances)" class="mb-4 flex flex-wrap items-center justify-between gap-2">
            <a-radio-group
                v-if="tabs.length > 1"
                :value="tab"
                button-style="solid"
                data-testid="balances-tabs"
                @change="(e) => openTab(e.target.value)"
            >
                <a-radio-button v-for="t in tabs" :key="t.key" :value="t.key" :data-testid="`balances-tab-${t.key}`">{{ t.label }}</a-radio-button>
            </a-radio-group>
            <span v-else />
            <!-- Why each balance is what it is, with who added the lines that made it so. -->
            <ExplainButton
                v-if="canExplainDrawer && canSeeBalances"
                route-name="wallet.explain"
                :payload="{ page: 'balances', tab, date: moneyByPlace?.date ?? null, location_id: locationId }"
                :feature="null"
                :ai-enabled="aiEnabled"
                label="Explain where my money is"
                title="Where your money is, in plain words"
                :subtitle="tab === 'stores' ? 'Every store' : activeLocation?.name"
                test-id="explain-balances"
            />
        </div>

        <AllStoresTable v-if="tab === 'stores' && allStores" :all-stores="allStores" />
        <BalanceCards
            v-else-if="canSeeBalances"
            :channels="channelBalances"
            :drawer-expected="drawerExpected"
            :money-by-place="moneyByPlace"
            :active-location="activeLocation"
            :active-location-id="locationId"
            :is-shift-closed="todayIsClosed"
        />
        <div v-else class="rounded-lg border border-gray-200 bg-white p-6 text-sm text-gray-600">
            <template v-if="hasPermission('payment-card-types.index')">
                Open <a-button type="link" class="h-auto p-0" @click="visit('payment-card-types.index')">Payment channels</a-button> to set up the
                store's card terminals, e-wallets and banks.
            </template>
            <template v-else>Ask a manager to show you the store's balances.</template>
        </div>
    </WalletLayout>
</template>
