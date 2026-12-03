<script setup>
import { computed, watch } from "vue";
import { Link } from "@inertiajs/vue3";
import { useDomainRoutes } from "@/Composables/useDomainRoutes";

/**
 * Paid by bank transfer or e-wallet: which of the business's accounts the money left (optional).
 * An account linked to a payment channel takes the money off that channel's balance in the wallet;
 * an unlinked one is only a label for reports.
 */
const props = defineProps({
    form: { type: Object, required: true },
    accounts: { type: Array, default: () => [] },
    size: { type: String, default: undefined },
});

const { getRoute } = useDomainRoutes();

const TYPES_FOR_METHOD = { bank: ["bank", "other"], ewallet: ["ewallet"] };
const ACCOUNT_NOUN = { bank: "bank account", ewallet: "e-wallet" };

/** This payment method is paid from one of the business's accounts, once any exist. */
const methodNeedsAccount = computed(() => props.form.payment_method in TYPES_FOR_METHOD);

const options = computed(() => {
    const types = TYPES_FOR_METHOD[props.form.payment_method] ?? [];
    return props.accounts
        .filter((a) => types.includes(a.type))
        .map((a) => ({ value: a.id, label: a.name, linked: (a.channels_count ?? 0) > 0 }));
});

const picked = computed(() => options.value.find((o) => o.value === props.form.financial_account_id));

const help = computed(() => {
    if (props.form.errors.financial_account_id) return props.form.errors.financial_account_id;
    if (!picked.value) return undefined;
    return picked.value.linked
        ? "Taken off this account's payment channel in Cash & wallet (the one at this store when it has one there)."
        : "No payment channel pays into this account, so no wallet balance changes. Connect one under Cash & wallet → Payment channels.";
});

// Another method, or an account that doesn't fit it: nothing to keep.
watch(options, (list) => {
    if (props.form.financial_account_id && !list.some((o) => o.value === props.form.financial_account_id)) {
        props.form.financial_account_id = null;
    }
});
</script>

<template>
    <a-form-item
        v-if="options.length"
        label="Account"
        :validate-status="form.errors.financial_account_id ? 'error' : picked && !picked.linked ? 'warning' : ''"
        :help="help"
    >
        <a-select
            v-model:value="form.financial_account_id"
            :options="options"
            placeholder="Which account? (optional)"
            allow-clear
            :size="size"
            data-testid="paid-from-account"
        />
    </a-form-item>

    <a-alert
        v-else-if="methodNeedsAccount"
        type="info"
        show-icon
        class="mb-4 md:col-span-2"
        data-testid="no-accounts-hint"
    >
        <template #message>
            No {{ ACCOUNT_NOUN[form.payment_method] }} added yet.
            <Link :href="getRoute('finance.balance-items.index', { tab: 'accounts' })" class="font-medium text-blue-600" data-testid="add-account-link">
                Add one under Finance → Bank, loans &amp; equipment
            </Link>
            to track which account this was paid from.
        </template>
    </a-alert>
</template>
