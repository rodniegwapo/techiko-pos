<script setup>
import { ref, computed } from "vue";
import { useMediaQuery } from "@vueuse/core";
import { router, usePage } from "@inertiajs/vue3";
import {
    IconPlus,
    IconReportMoney,
    IconEdit,
    IconTrash,
} from "@tabler/icons-vue";
import axios from "axios";
import { Modal, notification } from "ant-design-vue";

import ContentLayout from "@/Components/ContentLayout.vue";
import IconTooltipButton from "@/Components/buttons/IconTooltip.vue";
import WalletLayout from "@/Pages/Wallet/components/WalletLayout.vue";
import { useDomainRoutes } from "@/Composables/useDomainRoutes";
import { usePermissionsV2 } from "@/Composables/usePermissionV2";
import { useHelpers } from "@/Composables/useHelpers";

const { getRoute } = useDomainRoutes();
const { hasPermission } = usePermissionsV2();
const { formattedTotal } = useHelpers();

const page = usePage();

function firstValidationMessage(err) {
    const errors = err?.response?.data?.errors;
    if (errors && typeof errors === "object") {
        const first = Object.values(errors)[0];
        if (Array.isArray(first) && first.length) return first[0];
    }
    return err?.response?.data?.message || err?.message || null;
}

const props = defineProps({
    cardTypes: {
        type: Array,
        default: () => [],
    },
    /** Bank and e-wallet accounts a channel can pay into (Finance → Assets & loans). */
    accounts: {
        type: Array,
        default: () => [],
    },
    accountTypesForKind: {
        type: Object,
        default: () => ({ ewallet: ["ewallet"], bank: ["bank", "other"], card: ["bank", "other"] }),
    },
    walletCashTotals: {
        type: Object,
        default: () => ({ today_total: 0, yesterday_total: 0 }),
    },
    walletCreditTotals: {
        type: Object,
        default: () => ({ today_total: 0, yesterday_total: 0 }),
    },
    walletEwalletTotals: {
        type: Object,
        default: () => ({ today_total: 0, yesterday_total: 0 }),
    },
    walletBankTotals: {
        type: Object,
        default: () => ({ today_total: 0, yesterday_total: 0 }),
    },
    ledger: {
        type: Object,
        default: null,
    },
    runningCashBalance: {
        type: Number,
        default: null,
    },
    activeLocation: {
        type: Object,
        default: () => null,
    },
    cashControl: {
        type: Object,
        default: () => null,
    },
    walletPageMode: {
        type: String,
        default: "card-types",
    },
    canViewMoneyMovement: {
        type: Boolean,
        default: false,
    },
    canViewCardTypes: {
        type: Boolean,
        default: true,
    },
});

/** @param {string} url */
function queryObjectFromPageUrl(url) {
    if (!url || typeof url !== "string") {
        return {};
    }
    const idx = url.indexOf("?");
    if (idx === -1) {
        return {};
    }
    return Object.fromEntries(new URLSearchParams(url.slice(idx + 1)));
}

const activeLocationId = computed(() => {
    const q = queryObjectFromPageUrl(page.url);
    if (q.location_id && /^[0-9]+$/.test(String(q.location_id))) {
        return Number(q.location_id);
    }

    const fromWallet = props.activeLocation?.id;
    if (fromWallet != null) {
        return Number(fromWallet);
    }

    const fromShared = page.props?.currentLocation?.id;
    if (fromShared != null) {
        return Number(fromShared);
    }

    return null;
});

const activeBusinessDate = computed(() => {
    const q = queryObjectFromPageUrl(page.url);
    if (q.business_date) {
        return String(q.business_date);
    }

    return (
        props.cashControl?.business_date ||
        new Date().toISOString().slice(0, 10)
    );
});

/** A channel is a card terminal, an e-wallet (GCash, Maya…) or a bank account. */
const KINDS = [
    { value: "card", label: "Card", color: "blue" },
    { value: "ewallet", label: "E-wallet", color: "cyan" },
    { value: "bank", label: "Bank", color: "purple" },
];
const kindOf = (row) => KINDS.find((k) => k.value === (row?.kind || "card")) ?? KINDS[0];

const kindFilter = ref("all");
const rows = computed(() =>
    (props.cardTypes ?? []).filter(
        (row) => kindFilter.value === "all" || kindOf(row).value === kindFilter.value,
    ),
);

/** Today / yesterday paid sales per way of paying, shown above the list. */
const totalsBoxes = computed(() => [
    { title: "Credit", hint: "Paid credit sales (charge to account)", totals: props.walletCreditTotals },
    { title: "E-wallet", hint: "Paid e-wallet sales (GCash, Maya…)", totals: props.walletEwalletTotals },
    { title: "Bank", hint: "Paid bank sales", totals: props.walletBankTotals },
]);

const RELOAD_PROPS = [
    "cardTypes",
    "accounts",
    "walletCashTotals",
    "walletCreditTotals",
    "walletEwalletTotals",
    "walletBankTotals",
    "ledger",
    "runningCashBalance",
    "cashControl",
];

const isMdUp = useMediaQuery("(min-width: 768px)");

const cardTypeModalWidth = computed(() =>
    isMdUp.value ? 720 : "calc(100vw - 24px)",
);
const cardTypeModalRootStyle = computed(() =>
    isMdUp.value ? {} : { maxWidth: "100vw", top: "12px", paddingBottom: 0 },
);

const modalOpen = ref(false);
const editing = ref(null);
const formName = ref("");
const formKind = ref("card");
const formActive = ref(true);
const saving = ref(false);

/*
 * The account the channel pays into: an existing one (its id), a new one typed here ("new"), or
 * none (null). Two stores' BDO channels pick the same "BDO Savings", so its balance is theirs together.
 */
const NEW_ACCOUNT = "new";
const formAccount = ref(null);
const newAccount = ref({ name: "", account_number: "", balance: null });

const last4 = (n) => (n ? ` · ••${String(n).slice(-4)}` : "");
const accountOptions = computed(() => {
    const types = props.accountTypesForKind[formKind.value] ?? ["bank", "other"];
    return props.accounts
        .filter((a) => types.includes(a.type))
        .map((a) => {
            const others = (a.used_by ?? []).filter((u) => !editing.value || !u.startsWith(`${editing.value.name} (`));
            return {
                value: a.id,
                label: `${a.name}${last4(a.account_number)}`,
                hint: others.length ? `Also: ${others.join(", ")}` : "",
            };
        });
});
const accountKindWord = computed(() => (formKind.value === "ewallet" ? "e-wallet" : "bank"));

function resetAccount(row) {
    formAccount.value = row?.financial_account_id ?? null;
    newAccount.value = { name: "", account_number: "", balance: null };
}

/** A new type may not fit the picked account (GCash into a bank): pick again. */
function onKindChange() {
    if (formAccount.value && formAccount.value !== NEW_ACCOUNT && !accountOptions.value.some((o) => o.value === formAccount.value)) {
        formAccount.value = null;
    }
}

function accountPayload() {
    if (formAccount.value === NEW_ACCOUNT) {
        return {
            new_account: {
                name: String(newAccount.value.name || "").trim(),
                account_number: String(newAccount.value.account_number || "").trim() || null,
                balance: newAccount.value.balance === "" ? null : newAccount.value.balance,
            },
        };
    }
    return { financial_account_id: formAccount.value ?? null };
}

function openCreate() {
    editing.value = null;
    formName.value = "";
    // Adding while the list shows one kind adds that kind.
    formKind.value = kindFilter.value === "all" ? "card" : kindFilter.value;
    formActive.value = true;
    resetAccount(null);
    modalOpen.value = true;
}

function openEdit(row) {
    editing.value = row;
    formName.value = row.name;
    formKind.value = kindOf(row).value;
    formActive.value = !!row.is_active;
    resetAccount(row);
    modalOpen.value = true;
}

function closeModal() {
    modalOpen.value = false;
    editing.value = null;
}

async function save() {
    const name = String(formName.value || "").trim();
    if (!name) {
        notification.warning({ message: "Name is required." });
        return;
    }
    if (formAccount.value === NEW_ACCOUNT && !String(newAccount.value.name || "").trim()) {
        notification.warning({ message: "Type the new account's name, or pick an account." });
        return;
    }
    saving.value = true;
    try {
        if (editing.value?.id) {
            await axios.put(
                getRoute("payment-card-types.update", {
                    paymentCardType: editing.value.id,
                }),
                {
                    location_id: activeLocationId.value,
                    name,
                    kind: formKind.value,
                    is_active: formActive.value,
                    ...accountPayload(),
                },
            );
            notification.success({ message: "Payment channel updated." });
        } else {
            await axios.post(getRoute("payment-card-types.store"), {
                location_id: activeLocationId.value,
                name,
                kind: formKind.value,
                sort_order: 0,
                ...accountPayload(),
            });
            notification.success({ message: "Payment channel created." });
        }
        closeModal();
        router.reload({ only: RELOAD_PROPS });
    } catch (e) {
        const msg = firstValidationMessage(e) || "Could not save the payment channel.";
        notification.error({ message: msg });
    } finally {
        saving.value = false;
    }
}

const deletingId = ref(null);

function confirmRemove(row) {
    Modal.confirm({
        title: `Remove "${row.name}"?`,
        content:
            "Channels used on past sales can't be deleted; they will be deactivated instead.",
        okText: "Remove",
        okType: "danger",
        cancelText: "Cancel",
        onOk: () => remove(row),
    });
}

async function remove(row) {
    deletingId.value = row.id;
    try {
        const { data } = await axios.delete(
            getRoute("payment-card-types.destroy", {
                paymentCardType: row.id,
            }),
            {
                params: {
                    location_id: activeLocationId.value,
                },
            },
        );
        // The server says whether it deleted the type or only deactivated it (used on past sales).
        notification.success({ message: data?.message || "Payment channel removed." });
        router.reload({ only: RELOAD_PROPS });
    } catch (e) {
        const msg = firstValidationMessage(e) || "Could not remove the payment channel.";
        notification.error({ message: msg });
    } finally {
        deletingId.value = null;
    }
}

const columns = [
    { title: "Name", dataIndex: "name", key: "name" },
    { title: "Type", key: "kind", width: 120 },
    {
        title: "Status",
        key: "is_active",
        width: 100,
    },
    { title: "", key: "actions", width: 220 },
];

function goToMoneyDetailsPage(record) {
    const q = {};
    if (activeLocationId.value != null) {
        q.location_id = activeLocationId.value;
    }
    if (activeBusinessDate.value) {
        q.business_date = activeBusinessDate.value;
    }
    router.get(
        getRoute("payment-card-types.details", {
            paymentCardType: record.id,
        }),
        q,
    );
}

const showMobileSecondaryActions = computed(
    () =>
        hasPermission("payment-card-types.update") ||
        hasPermission("payment-card-types.destroy"),
);
</script>

<template>
    <WalletLayout :title="'Payment channels'" active="channels" :active-location="activeLocation">
            <div class="mt-6 w-full min-w-0 max-w-7xl">
                <div class="space-y-4">
                    <div class="mb-4 grid min-w-0 max-w-full grid-cols-1 gap-3 md:max-w-7xl md:grid-cols-3">
                        <div
                            v-for="box in totalsBoxes"
                            :key="box.title"
                            class="min-w-0 rounded-lg border border-gray-200 bg-white px-4 py-4 shadow-sm"
                        >
                            <div class="text-base font-semibold text-gray-900">
                                {{ box.title }}
                            </div>
                            <div class="mb-3 text-xs text-gray-500">
                                {{ box.hint }}
                            </div>
                            <div class="grid min-w-0 grid-cols-2 gap-3">
                                <div
                                    class="min-w-0 rounded-lg border border-gray-200 bg-gray-50 px-3 py-2"
                                >
                                    <div class="text-xs uppercase text-gray-500">
                                        Today
                                    </div>
                                    <div class="text-lg font-semibold text-green-700">
                                        {{ formattedTotal(Number(box.totals?.today_total) || 0) }}
                                    </div>
                                </div>
                                <div
                                    class="min-w-0 rounded-lg border border-gray-200 bg-gray-50 px-3 py-2"
                                >
                                    <div class="text-xs uppercase text-gray-500">
                                        Yesterday
                                    </div>
                                    <div class="text-lg font-semibold text-gray-800">
                                        {{ formattedTotal(Number(box.totals?.yesterday_total) || 0) }}
                                    </div>
                                </div>
                            </div>
                        </div>
                    </div>
                    <ContentLayout
                        title="Payment channels"
                        filter-class="flex flex-wrap items-center justify-end gap-2 w-full min-w-0"
                    >
                        <template #filters>
                            <a-radio-group
                                v-model:value="kindFilter"
                                button-style="solid"
                                size="small"
                                aria-label="Show channels of type"
                            >
                                <a-radio-button value="all">All</a-radio-button>
                                <a-radio-button
                                    v-for="k in KINDS"
                                    :key="k.value"
                                    :value="k.value"
                                    >{{ k.label }}</a-radio-button
                                >
                            </a-radio-group>
                            <div
                                v-if="hasPermission('payment-card-types.store')"
                                class="w-full md:w-auto"
                            >
                                <a-button
                                    type="primary"
                                    class="flex w-full items-center justify-center border border-green-500 bg-white text-green-500 md:inline-flex md:w-auto"
                                    @click="openCreate"
                                >
                                    <template #icon>
                                        <IconPlus class="h-4 w-4" />
                                    </template>
                                    Add channel
                                </a-button>
                            </div>
                        </template>

                        <template #table>
                            <a-table
                                v-if="isMdUp"
                                :columns="columns"
                                :data-source="rows"
                                :pagination="false"
                                row-key="id"
                                :locale="{
                                    emptyText:
                                        'No payment channels yet. Add a card terminal, e-wallet or bank to take those payments on Sales.',
                                }"
                            >
                                <template #bodyCell="{ column, record }">
                                    <template v-if="column.key === 'name'">
                                        <div>{{ record.name }}</div>
                                        <div v-if="record.account" class="text-xs text-gray-500" data-testid="channel-account">
                                            Pays into {{ record.account.name }}{{ last4(record.account.account_number) }}
                                        </div>
                                    </template>
                                    <template v-else-if="column.key === 'kind'">
                                        <a-tag :color="kindOf(record).color">{{
                                            kindOf(record).label
                                        }}</a-tag>
                                    </template>
                                    <template v-else-if="column.key === 'is_active'">
                                        <a-tag
                                            :color="
                                                record.is_active
                                                    ? 'green'
                                                    : 'default'
                                            "
                                        >
                                            {{
                                                record.is_active
                                                    ? "Active"
                                                    : "Inactive"
                                            }}
                                        </a-tag>
                                    </template>
                                    <template
                                        v-else-if="column.key === 'actions'"
                                    >
                                        <a-space>
                                            <IconTooltipButton
                                                v-if="
                                                    hasPermission(
                                                        'payment-card-types.money',
                                                    )
                                                "
                                                name="View payment details"
                                                hover="hover:bg-emerald-600"
                                                @click="
                                                    goToMoneyDetailsPage(
                                                        record,
                                                    )
                                                "
                                            >
                                                <IconReportMoney
                                                    size="20"
                                                    class="mx-auto"
                                                />
                                            </IconTooltipButton>
                                            <IconTooltipButton
                                                v-if="
                                                    hasPermission(
                                                        'payment-card-types.update',
                                                    )
                                                "
                                                name="Edit channel"
                                                hover="hover:bg-blue-500"
                                                @click="openEdit(record)"
                                            >
                                                <IconEdit
                                                    size="20"
                                                    class="mx-auto"
                                                />
                                            </IconTooltipButton>
                                            <IconTooltipButton
                                                v-if="
                                                    hasPermission(
                                                        'payment-card-types.destroy',
                                                    )
                                                "
                                                name="Remove channel"
                                                hover="hover:bg-red-600"
                                                :loading="
                                                    deletingId === record.id
                                                "
                                                @click="confirmRemove(record)"
                                            >
                                                <IconTrash
                                                    size="20"
                                                    class="mx-auto"
                                                />
                                            </IconTooltipButton>
                                        </a-space>
                                    </template>
                                </template>
                            </a-table>

                            <div v-else class="px-2 py-2 md:px-0">
                                <a-spin :spinning="deletingId != null">
                                    <div
                                        v-if="!rows.length"
                                        class="py-12 text-center text-sm text-gray-500"
                                    >
                                        No payment channels yet. Add a card
                                        terminal, e-wallet or bank to take those
                                        payments on Sales.
                                    </div>
                                    <div v-else class="flex flex-col gap-3">
                                        <div
                                            v-for="record in rows"
                                            :key="record.id"
                                            class="overflow-hidden rounded-lg border border-gray-200 bg-white shadow-sm"
                                        >
                                            <div class="px-4 py-3">
                                                <div
                                                    class="truncate text-base font-semibold text-gray-900"
                                                >
                                                    {{ record.name }}
                                                </div>
                                                <div v-if="record.account" class="truncate text-xs text-gray-500">
                                                    Pays into {{ record.account.name }}{{ last4(record.account.account_number) }}
                                                </div>
                                                <div
                                                    class="mt-2 flex flex-wrap items-center gap-2"
                                                >
                                                    <a-tag
                                                        :color="kindOf(record).color"
                                                        class="m-0 text-xs"
                                                        >{{ kindOf(record).label }}</a-tag
                                                    >
                                                    <a-tag
                                                        :color="
                                                            record.is_active
                                                                ? 'green'
                                                                : 'default'
                                                        "
                                                        class="m-0 text-xs"
                                                    >
                                                        {{
                                                            record.is_active
                                                                ? "Active"
                                                                : "Inactive"
                                                        }}
                                                    </a-tag>
                                                </div>
                                            </div>

                                            <div
                                                class="border-t border-gray-100 px-4 py-3"
                                            >
                                                <div
                                                    class="flex flex-col gap-2"
                                                >
                                                    <a-button
                                                        v-if="
                                                            hasPermission(
                                                                'payment-card-types.money',
                                                            )
                                                        "
                                                        class="flex items-center justify-center gap-2"
                                                        @click="
                                                            goToMoneyDetailsPage(
                                                                record,
                                                            )
                                                        "
                                                    >
                                                        <template #icon>
                                                            <IconReportMoney
                                                                size="18"
                                                            />
                                                        </template>
                                                        View payment details
                                                    </a-button>
                                                    <div
                                                        v-if="
                                                            showMobileSecondaryActions
                                                        "
                                                        class="grid grid-cols-2 gap-2"
                                                    >
                                                        <a-button
                                                            v-if="
                                                                hasPermission(
                                                                    'payment-card-types.update',
                                                                )
                                                            "
                                                            class="flex items-center justify-center gap-2"
                                                            @click="
                                                                openEdit(record)
                                                            "
                                                        >
                                                            <template #icon>
                                                                <IconEdit
                                                                    size="18"
                                                                />
                                                            </template>
                                                            Edit
                                                        </a-button>
                                                        <a-button
                                                            v-if="
                                                                hasPermission(
                                                                    'payment-card-types.destroy',
                                                                )
                                                            "
                                                            class="flex items-center justify-center gap-2"
                                                            danger
                                                            :loading="
                                                                deletingId ===
                                                                record.id
                                                            "
                                                            @click="
                                                                confirmRemove(
                                                                    record,
                                                                )
                                                            "
                                                        >
                                                            <template #icon>
                                                                <IconTrash
                                                                    size="18"
                                                                />
                                                            </template>
                                                            Remove
                                                        </a-button>
                                                    </div>
                                                </div>
                                            </div>
                                        </div>
                                    </div>
                                </a-spin>
                            </div>
                        </template>
                    </ContentLayout>
                </div>
            </div>
            <a-modal
                v-model:visible="modalOpen"
                :title="editing ? 'Edit payment channel' : 'Add payment channel'"
                :width="cardTypeModalWidth"
                :style="cardTypeModalRootStyle"
                centered
                :confirm-loading="saving"
                ok-text="Save"
                destroy-on-close
                @ok="save"
                @cancel="closeModal"
            >
                <div class="flex flex-col gap-4 pt-2">
                    <div>
                        <div class="text-sm text-gray-600 mb-1">Type</div>
                        <a-radio-group
                            v-model:value="formKind"
                            button-style="solid"
                            aria-label="Channel type"
                            @change="onKindChange"
                        >
                            <a-radio-button
                                v-for="k in KINDS"
                                :key="k.value"
                                :value="k.value"
                                >{{ k.label }}</a-radio-button
                            >
                        </a-radio-group>
                    </div>
                    <div>
                        <div class="text-sm text-gray-600 mb-1">
                            Display name
                        </div>
                        <a-input
                            v-model:value="formName"
                            placeholder="e.g. GCash, Maya, BDO, Visa terminal"
                            maxlength="255"
                        />
                    </div>
                    <div>
                        <div class="text-sm text-gray-600 mb-1">
                            {{ formKind === "card" ? "Settles into account" : "Account" }}
                        </div>
                        <a-select
                            v-model:value="formAccount"
                            class="w-full"
                            allow-clear
                            :placeholder="`No account (pick or add the ${accountKindWord} account)`"
                            data-testid="channel-account-select"
                        >
                            <a-select-option v-for="o in accountOptions" :key="o.value" :value="o.value">
                                <div>{{ o.label }}</div>
                                <div v-if="o.hint" class="text-xs text-gray-400">{{ o.hint }}</div>
                            </a-select-option>
                            <a-select-option :value="NEW_ACCOUNT">+ New {{ accountKindWord }} account</a-select-option>
                        </a-select>
                        <div class="text-xs text-gray-500 mt-1">
                            The same account at another store? Pick it: both stores' money adds up in it on Finance → Assets &amp; loans.
                        </div>
                    </div>
                    <div v-if="formAccount === NEW_ACCOUNT" class="grid grid-cols-1 gap-3 rounded-lg border border-gray-200 p-3 md:grid-cols-3">
                        <div>
                            <div class="text-xs text-gray-600 mb-1">Account name</div>
                            <a-input v-model:value="newAccount.name" placeholder="e.g. BDO Savings" maxlength="120" data-testid="new-account-name" />
                        </div>
                        <div>
                            <div class="text-xs text-gray-600 mb-1">Account number (optional)</div>
                            <a-input v-model:value="newAccount.account_number" placeholder="e.g. 0012-3456-7890" maxlength="60" />
                        </div>
                        <div>
                            <div class="text-xs text-gray-600 mb-1">Balance today (optional)</div>
                            <a-input-number v-model:value="newAccount.balance" class="w-full" :precision="2" placeholder="₱0.00" />
                        </div>
                    </div>
                    <div
                        v-if="editing"
                        class="flex items-center justify-between gap-4"
                    >
                        <span class="text-sm text-gray-600">Active</span>
                        <a-switch v-model:checked="formActive" />
                    </div>
                </div>
            </a-modal>
    </WalletLayout>
</template>
