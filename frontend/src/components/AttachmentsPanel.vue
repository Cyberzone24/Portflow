<script setup>
import { computed, onBeforeUnmount, onMounted, ref, watch } from "vue";
import {
    Camera,
    ChevronLeft,
    ChevronRight,
    Download,
    FileText,
    Paperclip,
    Pencil,
    Trash2,
    Upload,
    X,
} from "@lucide/vue";
import api, { errorMessage } from "../utils/api";
import { formatDate } from "../utils/network";
import ErrorBox from "./ErrorBox.vue";
import { t } from '../i18n'

/** Anhänge (Fotos, Dokumente) an einem Gerät oder Ort: Liste, Vorschau, Upload per Auswahl, Kamera oder Ziehen */
const props = defineProps({
    kind: {
        type: String,
        required: true,
        validator: (v) => ["devices", "locations"].includes(v),
    },
    id: { type: String, required: true },
});
const emit = defineEmits(["count"]);

const items = ref([]);
const meta = ref({ can_edit: false, max_kb: 0, extensions: [] });
const loaded = ref(false);
const error = ref("");
const uploading = ref(null); // { done, total, name }
const dragging = ref(false);
const editing = ref(null);
const viewer = ref(null); // Index in images
const fileInput = ref(null);
const cameraInput = ref(null);

const images = computed(() => items.value.filter((a) => a.image));
const files = computed(() => items.value.filter((a) => !a.image));
const accept = computed(() =>
    meta.value.extensions.map((e) => `.${e}`).join(","),
);

async function load() {
    error.value = "";
    try {
        const { data } = await api.get(
            `/api/v1/${props.kind}/${props.id}/attachments`,
        );
        items.value = data.data;
        meta.value = data.meta;
        emit("count", items.value.length);
    } catch (e) {
        error.value = errorMessage(e);
    } finally {
        loaded.value = true;
    }
}

function formatSize(bytes) {
    if (bytes < 1024) return `${bytes} B`;
    if (bytes < 1024 * 1024) return `${(bytes / 1024).toFixed(0)} KB`;
    return `${(bytes / 1024 / 1024).toFixed(1).replace(".", ",")} MB`;
}

async function upload(list) {
    const queue = Array.from(list || []);
    if (!queue.length) return;
    error.value = "";
    const failed = [];
    uploading.value = { done: 0, total: queue.length, name: "" };
    for (const file of queue) {
        uploading.value.name = file.name;
        if (meta.value.max_kb && file.size > meta.value.max_kb * 1024) {
            failed.push(
                t('{name}: größer als {p1}', { name: file.name, p1: formatSize(meta.value.max_kb * 1024) }),
            );
        } else {
            const body = new FormData();
            body.append("file", file);
            try {
                const { data } = await api.post(
                    `/api/v1/${props.kind}/${props.id}/attachments`,
                    body,
                    { headers: { "Content-Type": "multipart/form-data" } },
                );
                items.value.unshift(data.data);
            } catch (e) {
                failed.push(`${file.name}: ${errorMessage(e)}`);
            }
        }
        uploading.value.done++;
    }
    uploading.value = null;
    error.value = failed.join(" · ");
    emit("count", items.value.length);
}

function picked(event) {
    upload(event.target.files);
    event.target.value = "";
}

function dropped(event) {
    dragging.value = false;
    if (meta.value.can_edit) upload(event.dataTransfer.files);
}

function edit(a) {
    editing.value = {
        id: a.id,
        name: a.name,
        description: a.description || "",
    };
}

async function save() {
    try {
        const { data } = await api.patch(
            `/api/v1/attachments/${editing.value.id}`,
            {
                name: editing.value.name,
                description: editing.value.description || null,
            },
        );
        items.value = items.value.map((a) =>
            a.id === data.data.id ? data.data : a,
        );
        editing.value = null;
    } catch (e) {
        error.value = errorMessage(e);
    }
}

async function remove(a) {
    if (!confirm(t('Anhang „{name}“ löschen?', { name: a.name }))) return;
    try {
        await api.delete(`/api/v1/attachments/${a.id}`);
        items.value = items.value.filter((x) => x.id !== a.id);
        if (viewer.value !== null)
            viewer.value = images.value.length
                ? Math.min(viewer.value, images.value.length - 1)
                : null;
        emit("count", items.value.length);
    } catch (e) {
        error.value = errorMessage(e);
    }
}

function step(delta) {
    const n = images.value.length;
    if (n) viewer.value = (viewer.value + delta + n) % n;
}

function onKey(event) {
    if (viewer.value === null) return;
    if (event.key === "Escape") viewer.value = null;
    if (event.key === "ArrowLeft") step(-1);
    if (event.key === "ArrowRight") step(1);
}

onMounted(() => {
    load();
    window.addEventListener("keydown", onKey);
});
onBeforeUnmount(() => window.removeEventListener("keydown", onKey));
watch(() => props.id, load);
</script>

<template>
    <section
        class="space-y-2"
        data-testid="attachments"
        @dragover.prevent="dragging = meta.can_edit"
        @dragleave.prevent="dragging = false"
        @drop.prevent="dropped"
    >
        <div class="flex flex-wrap items-center justify-between gap-2">
            <h2 class="flex items-center gap-2 text-lg font-semibold">
                <Paperclip class="h-4 w-4 text-gray-500" /> {{ $t('Anhänge') }}
                <span class="text-sm font-normal text-gray-500"
                    >({{ items.length }})</span
                >
            </h2>
            <div v-if="meta.can_edit" class="flex gap-2">
                <button
                    class="btn-secondary sm:hidden"
                    @click="cameraInput.click()"
                >
                    <Camera class="h-4 w-4" /> {{ $t('Foto') }}
                </button>
                <button
                    class="btn-secondary"
                    :disabled="!!uploading"
                    @click="fileInput.click()"
                >
                    <Upload class="h-4 w-4" /> {{ $t('Hochladen') }}
                </button>
                <input
                    ref="fileInput"
                    type="file"
                    multiple
                    class="hidden"
                    :accept="accept"
                    data-testid="attachment-input"
                    @change="picked"
                />
                <input
                    ref="cameraInput"
                    type="file"
                    accept="image/*"
                    capture="environment"
                    class="hidden"
                    @change="picked"
                />
            </div>
        </div>
        <ErrorBox :message="error" />
        <p v-if="uploading" class="text-sm text-blue-400">
            {{ $t('Lade hoch: {name} ({p1}/{total})', { name: uploading.name, p1: uploading.done + 1, total: uploading.total }) }}
        </p>

        <div
            class="card space-y-3"
            :class="dragging ? 'ring-2 ring-blue-500' : ''"
        >
            <p v-if="loaded && !items.length" class="text-sm text-gray-500">
                {{ $t('Keine Anhänge.') }}<template v-if="meta.can_edit">
                    {{ $t('Dateien hierher ziehen oder „Hochladen“ – Fotos, Datenblätter, Pläne, Konfigurationen (bis {p0}).', { p0: formatSize(meta.max_kb * 1024) }) }}</template
                >
            </p>

            <div
                v-if="images.length"
                class="grid grid-cols-2 gap-2 sm:grid-cols-3 lg:grid-cols-5"
            >
                <figure
                    v-for="(a, i) in images"
                    :key="a.id"
                    class="group relative overflow-hidden rounded border border-gray-800 bg-gray-900"
                >
                    <button
                        class="block aspect-[4/3] w-full"
                        :title="a.description || a.name" :aria-label="a.description || a.name"
                        @click="viewer = i"
                    >
                        <img
                            :src="a.url"
                            :alt="a.name"
                            loading="lazy"
                            class="h-full w-full object-cover"
                        />
                    </button>
                    <figcaption
                        class="truncate px-2 py-1 text-xs text-gray-400"
                    >
                        {{ a.description || a.name }}
                    </figcaption>
                </figure>
            </div>

            <div v-if="files.length" class="divide-y divide-gray-800">
                <div
                    v-for="a in files"
                    :key="a.id"
                    class="flex items-center gap-3 py-2 text-sm"
                >
                    <FileText class="h-5 w-5 shrink-0 text-gray-500" />
                    <div class="min-w-0 flex-1">
                        <a
                            :href="a.inline ? a.url : a.download_url"
                            :target="a.inline ? '_blank' : null"
                            class="block truncate hover:text-blue-400"
                            >{{ a.name }}</a
                        >
                        <div class="truncate text-xs text-gray-500">
                            {{ formatSize(a.size) }} ·
                            {{ formatDate(a.created_at)
                            }}<template v-if="a.uploaded_by">
                                · {{ a.uploaded_by }}</template
                            ><template v-if="a.description">
                                · {{ a.description }}</template
                            >
                        </div>
                    </div>
                    <a
                        :href="a.download_url"
                        class="rounded p-1.5 text-gray-400 hover:bg-gray-800 hover:text-white"
                        :title="$t('Herunterladen')" :aria-label="$t('Herunterladen')"
                        ><Download class="h-4 w-4"
                    /></a>
                    <template v-if="meta.can_edit">
                        <button
                            class="rounded p-1.5 text-gray-400 hover:bg-gray-800 hover:text-amber-400"
                            :title="$t('Bearbeiten')" :aria-label="$t('Bearbeiten')"
                            @click="edit(a)"
                        >
                            <Pencil class="h-4 w-4" />
                        </button>
                        <button
                            class="rounded p-1.5 text-gray-400 hover:bg-gray-800 hover:text-red-400"
                            :title="$t('Löschen')" :aria-label="$t('Löschen')"
                            @click="remove(a)"
                        >
                            <Trash2 class="h-4 w-4" />
                        </button>
                    </template>
                </div>
            </div>

            <form
                v-if="editing"
                class="grid gap-2 border-t border-gray-800 pt-3 md:grid-cols-3"
                @submit.prevent="save"
            >
                <div>
                    <label class="label">{{ $t('Dateiname') }}</label
                    ><input
                        v-model="editing.name"
                        class="input"
                        required
                        maxlength="255"
                    />
                </div>
                <div class="md:col-span-2">
                    <label class="label">{{ $t('Beschreibung') }}</label
                    ><input
                        v-model="editing.description"
                        class="input"
                        maxlength="500"
                    />
                </div>
                <div class="flex justify-end gap-2 md:col-span-3">
                    <button
                        type="button"
                        class="btn-secondary"
                        @click="editing = null"
                    >
                        {{ $t('Abbrechen') }}
                    </button>
                    <button class="btn-primary">{{ $t('Speichern') }}</button>
                </div>
            </form>
        </div>

        <Teleport to="body">
            <div
                v-if="viewer !== null && images[viewer]"
                class="appear-fade fixed inset-0 z-50 flex flex-col bg-black/90 text-neutral-200"
                data-testid="attachment-viewer"
                @click.self="viewer = null"
            >
                <div
                    class="flex items-center gap-3 px-4 py-3 text-sm text-neutral-200"
                >
                    <div class="min-w-0 flex-1">
                        <div class="truncate font-medium">
                            {{ images[viewer].name }}
                        </div>
                        <div class="truncate text-xs text-neutral-400">
                            <template v-if="images[viewer].width"
                                >{{ images[viewer].width }} ×
                                {{ images[viewer].height }} · </template
                            >{{ formatSize(images[viewer].size) }} ·
                            {{ formatDate(images[viewer].created_at)
                            }}<template v-if="images[viewer].uploaded_by">
                                · {{ images[viewer].uploaded_by }}</template
                            >
                        </div>
                    </div>
                    <a
                        :href="images[viewer].download_url"
                        class="rounded p-2 hover:bg-white/10"
                        :title="$t('Herunterladen')" :aria-label="$t('Herunterladen')"
                        ><Download class="h-5 w-5"
                    /></a>
                    <template v-if="meta.can_edit">
                        <button
                            class="rounded p-2 hover:bg-white/10"
                            :title="$t('Bearbeiten')" :aria-label="$t('Bearbeiten')"
                            @click="
                                edit(images[viewer]);
                                viewer = null;
                            "
                        >
                            <Pencil class="h-5 w-5" />
                        </button>
                        <button
                            class="rounded p-2 hover:bg-white/10 hover:text-red-400"
                            :title="$t('Löschen')" :aria-label="$t('Löschen')"
                            @click="remove(images[viewer])"
                        >
                            <Trash2 class="h-5 w-5" />
                        </button>
                    </template>
                    <button
                        class="rounded p-2 hover:bg-white/10"
                        :title="$t('Schließen (Esc)')" :aria-label="$t('Schließen (Esc)')"
                        @click="viewer = null"
                    >
                        <X class="h-5 w-5" />
                    </button>
                </div>
                <div
                    class="relative flex min-h-0 flex-1 items-center justify-center px-12 pb-4"
                    @click.self="viewer = null"
                >
                    <button
                        v-if="images.length > 1"
                        class="absolute left-2 rounded p-2 text-neutral-200 hover:bg-white/10"
                        :title="$t('Vorheriges')" :aria-label="$t('Vorheriges')"
                        @click="step(-1)"
                    >
                        <ChevronLeft class="h-7 w-7" />
                    </button>
                    <img
                        :src="images[viewer].url"
                        :alt="images[viewer].name"
                        class="max-h-full max-w-full object-contain"
                    />
                    <button
                        v-if="images.length > 1"
                        class="absolute right-2 rounded p-2 text-neutral-200 hover:bg-white/10"
                        :title="$t('Nächstes')" :aria-label="$t('Nächstes')"
                        @click="step(1)"
                    >
                        <ChevronRight class="h-7 w-7" />
                    </button>
                </div>
                <p
                    v-if="images[viewer].description"
                    class="px-4 pb-4 text-center text-sm text-neutral-300"
                >
                    {{ images[viewer].description }}
                </p>
            </div>
        </Teleport>
    </section>
</template>
