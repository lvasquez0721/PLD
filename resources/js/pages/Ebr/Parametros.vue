<script setup lang="ts">
import ParametrosEditor from '@/components/pages/ebr/ParametrosEditor.vue';
import AppLayout from '@/layouts/AppLayout.vue';
import { type BreadcrumbItem } from '@/types';
import { Head, router, useForm } from '@inertiajs/vue3';
import {
    AlertTriangle,
    CheckCircle2,
    RotateCcw,
    Save,
    Settings2,
    Star,
} from 'lucide-vue-next';
import { computed, ref } from 'vue';

const props = defineProps<{
    versiones: any[];
    activo: any;
    parametrosDefault: any;
    nivelesEfectividad: Record<string, number>;
    puedeEditar: boolean;
}>();

const breadcrumbs: BreadcrumbItem[] = [
    { title: 'EBR / Evaluación de Riesgos', href: '/ebr' },
    { title: 'Parámetros de metodología', href: '/ebr/parametros' },
];

const seleccionadaId = ref<number>(props.activo?.id ?? props.versiones[0]?.id);
const seleccionada = computed(() =>
    props.versiones.find((v) => v.id === seleccionadaId.value),
);
const valores = ref<any>(
    copiar(seleccionada.value?.valores ?? props.parametrosDefault),
);

const nuevaForm = useForm({
    version: '',
    nombre: '',
    vigente_desde: new Date().toISOString().slice(0, 10),
    notas: '',
    activo: true,
    valores: {},
});

const edicionForm = useForm({
    nombre: '',
    vigente_desde: '',
    notas: '',
    valores: {},
});

function copiar(valor: any): any {
    return JSON.parse(JSON.stringify(valor ?? {}));
}

function seleccionar(version: any): void {
    seleccionadaId.value = version.id;
    valores.value = copiar(version.valores);
    nuevaForm.reset();
    edicionForm.clearErrors();
}

function restaurar(): void {
    valores.value = copiar(props.parametrosDefault);
}

function sumaPesos(): number {
    return Object.values(valores.value?.institucion?.pesos ?? {}).reduce(
        (total: number, valor: any) => total + Number(valor ?? 0),
        0,
    );
}

function totalEntidad(): number {
    const niveles =
        valores.value?.niveles_efectividad ?? props.nivelesEfectividad;
    return (valores.value?.mitigantes ?? [])
        .filter((m: any) => m.scope === 'entidad')
        .reduce(
            (total: number, m: any) =>
                total + Number(m.max ?? 0) * Number(niveles[m.nivel] ?? 1),
            0,
        );
}

const advertencias = computed(() => {
    const lista: string[] = [];
    if (Math.abs(sumaPesos() - 1) > 0.0001) {
        lista.push(
            `Los pesos institucionales suman ${(sumaPesos() * 100).toFixed(2)}%.`,
        );
    }
    if (Math.abs(totalEntidad() - 0.35) > 0.0001) {
        lista.push(
            `El total de mitigantes de entidad es ${(totalEntidad() * 100).toFixed(2)}%.`,
        );
    }

    return lista;
});

function guardarNueva(): void {
    nuevaForm.valores = copiar(valores.value);
    nuevaForm.post('/ebr/parametros', {
        preserveScroll: true,
        onSuccess: () => {
            nuevaForm.reset('version', 'nombre', 'notas');
        },
    });
}

function actualizar(): void {
    if (!seleccionada.value) return;
    edicionForm.nombre = seleccionada.value.nombre;
    edicionForm.vigente_desde = seleccionada.value.vigente_desde ?? '';
    edicionForm.notas = seleccionada.value.notas ?? '';
    edicionForm.valores = copiar(valores.value);
    edicionForm.put(`/ebr/parametros/${seleccionada.value.id}`, {
        preserveScroll: true,
    });
}

function activar(version: any): void {
    router.post(
        `/ebr/parametros/${version.id}/activar`,
        {},
        { preserveScroll: true },
    );
}
</script>

<template>
    <Head title="Parámetros EBR" />
    <AppLayout :breadcrumbs="breadcrumbs">
        <div class="flex h-full flex-1 flex-col gap-6 p-4 md:p-6">
            <div
                class="flex flex-col gap-3 xl:flex-row xl:items-start xl:justify-between"
            >
                <div>
                    <div
                        class="flex items-center gap-2 text-sm font-medium text-emerald-600 dark:text-emerald-400"
                    >
                        <Settings2 class="h-4 w-4" /> Metodología configurable
                    </div>
                    <h1 class="mt-1 text-2xl font-semibold">Parámetros EBR</h1>
                    <p class="mt-1 max-w-3xl text-sm text-slate-500">
                        Los valores iniciales son los de la metodología 2025.
                        Cada vez que guardas una versión nueva, los ejercicios
                        conservan su snapshot y puedes comparar resultados.
                    </p>
                </div>
                <div
                    class="rounded-xl border border-slate-200 bg-white px-4 py-3 text-sm dark:border-neutral-800 dark:bg-neutral-950"
                >
                    <div class="text-xs text-slate-500">Versión activa</div>
                    <div class="font-semibold">
                        {{ activo?.version }} · {{ activo?.nombre }}
                    </div>
                </div>
            </div>

            <div
                v-if="advertencias.length"
                class="rounded-xl border border-amber-200 bg-amber-50 px-4 py-3 text-sm text-amber-800 dark:border-amber-500/30 dark:bg-amber-500/10 dark:text-amber-300"
            >
                <div class="flex gap-2">
                    <AlertTriangle class="mt-0.5 h-4 w-4 shrink-0" />
                    <ul class="list-disc space-y-1 pl-4">
                        <li v-for="a in advertencias" :key="a">{{ a }}</li>
                    </ul>
                </div>
            </div>

            <div class="grid gap-5 xl:grid-cols-[320px_1fr]">
                <aside class="space-y-3">
                    <div
                        class="rounded-2xl border border-slate-200 bg-white p-3 shadow-sm dark:border-neutral-800 dark:bg-neutral-950"
                    >
                        <h2
                            class="px-2 py-1 text-xs font-semibold tracking-wide text-slate-500 uppercase"
                        >
                            Versiones
                        </h2>
                        <button
                            v-for="version in versiones"
                            :key="version.id"
                            class="mt-1 flex w-full items-start justify-between gap-2 rounded-xl px-3 py-2 text-left text-sm transition"
                            :class="
                                version.id === seleccionadaId
                                    ? 'bg-emerald-50 text-emerald-900 dark:bg-emerald-500/10 dark:text-emerald-200'
                                    : 'hover:bg-slate-50 dark:hover:bg-neutral-900'
                            "
                            @click="seleccionar(version)"
                        >
                            <span>
                                <span
                                    class="flex items-center gap-1.5 font-semibold"
                                >
                                    {{ version.version }}
                                    <Star
                                        v-if="version.activo"
                                        class="h-3.5 w-3.5 fill-amber-400 text-amber-500"
                                    />
                                </span>
                                <span class="block text-xs text-slate-500">{{
                                    version.nombre
                                }}</span>
                                <span class="block text-[10px] text-slate-400">
                                    {{ version.ejercicios_count }} ejercicio(s)
                                    ·
                                    {{ version.vigente_desde ?? 'sin fecha' }}
                                </span>
                            </span>
                            <span
                                v-if="version.activo"
                                class="rounded-full bg-emerald-100 px-2 py-0.5 text-[10px] font-medium text-emerald-700 dark:bg-emerald-500/20 dark:text-emerald-300"
                                >Activa</span
                            >
                        </button>
                    </div>

                    <div
                        v-if="puedeEditar"
                        class="rounded-2xl border border-slate-200 bg-white p-4 shadow-sm dark:border-neutral-800 dark:bg-neutral-950"
                    >
                        <h2 class="font-semibold">
                            Guardar como nueva versión
                        </h2>
                        <p class="mt-1 text-xs text-slate-500">
                            Conserva la versión anterior y el snapshot de los
                            ejercicios ya calculados.
                        </p>
                        <form
                            class="mt-3 space-y-3"
                            @submit.prevent="guardarNueva"
                        >
                            <label class="block text-sm">
                                <span class="text-slate-600 dark:text-slate-300"
                                    >Versión</span
                                >
                                <input
                                    v-model="nuevaForm.version"
                                    placeholder="2026.1"
                                    class="mt-1 w-full rounded-lg border border-slate-300 px-3 py-2 dark:border-neutral-700 dark:bg-neutral-900"
                                    required
                                />
                            </label>
                            <label class="block text-sm">
                                <span class="text-slate-600 dark:text-slate-300"
                                    >Nombre</span
                                >
                                <input
                                    v-model="nuevaForm.nombre"
                                    placeholder="Metodología EBR 2026.1"
                                    class="mt-1 w-full rounded-lg border border-slate-300 px-3 py-2 dark:border-neutral-700 dark:bg-neutral-900"
                                    required
                                />
                            </label>
                            <label class="block text-sm">
                                <span class="text-slate-600 dark:text-slate-300"
                                    >Vigente desde</span
                                >
                                <input
                                    v-model="nuevaForm.vigente_desde"
                                    type="date"
                                    class="mt-1 w-full rounded-lg border border-slate-300 px-3 py-2 dark:border-neutral-700 dark:bg-neutral-900"
                                />
                            </label>
                            <label class="flex items-center gap-2 text-sm">
                                <input
                                    v-model="nuevaForm.activo"
                                    type="checkbox"
                                />
                                Activarla al guardar
                            </label>
                            <button
                                type="submit"
                                class="inline-flex w-full items-center justify-center gap-2 rounded-lg bg-emerald-600 px-3 py-2 text-sm font-semibold text-white hover:bg-emerald-700"
                            >
                                <Save class="h-4 w-4" /> Crear versión
                            </button>
                        </form>
                    </div>
                </aside>

                <main class="min-w-0 space-y-4">
                    <div
                        class="flex flex-wrap items-center justify-between gap-2 rounded-2xl border border-slate-200 bg-white p-4 shadow-sm dark:border-neutral-800 dark:bg-neutral-950"
                    >
                        <div>
                            <h2 class="font-semibold">
                                {{ seleccionada?.version }} ·
                                {{ seleccionada?.nombre }}
                            </h2>
                            <p class="text-xs text-slate-500">
                                {{ seleccionada?.ejercicios_count ?? 0 }}
                                ejercicio(s) usan esta versión.
                            </p>
                        </div>
                        <div class="flex flex-wrap gap-2">
                            <button
                                class="inline-flex items-center gap-2 rounded-lg border border-slate-300 px-3 py-2 text-sm font-semibold hover:bg-slate-100 dark:border-neutral-700 dark:hover:bg-neutral-800"
                                @click="restaurar"
                            >
                                <RotateCcw class="h-4 w-4" /> Restaurar 2025
                            </button>
                            <button
                                v-if="
                                    puedeEditar &&
                                    seleccionada &&
                                    !seleccionada.activo
                                "
                                class="inline-flex items-center gap-2 rounded-lg border border-emerald-300 px-3 py-2 text-sm font-semibold text-emerald-700 hover:bg-emerald-50 dark:border-emerald-500/40 dark:text-emerald-300 dark:hover:bg-emerald-500/10"
                                @click="activar(seleccionada)"
                            >
                                <CheckCircle2 class="h-4 w-4" /> Activar
                            </button>
                            <button
                                v-if="
                                    puedeEditar &&
                                    seleccionada &&
                                    seleccionada.ejercicios_count === 0
                                "
                                class="inline-flex items-center gap-2 rounded-lg bg-slate-900 px-3 py-2 text-sm font-semibold text-white hover:bg-slate-700 dark:bg-slate-100 dark:text-slate-900"
                                @click="actualizar"
                            >
                                <Save class="h-4 w-4" /> Guardar versión
                            </button>
                        </div>
                    </div>

                    <div
                        v-if="
                            puedeEditar &&
                            seleccionada &&
                            seleccionada.ejercicios_count > 0
                        "
                        class="rounded-xl border border-slate-200 bg-slate-50 px-4 py-3 text-xs text-slate-600 dark:border-neutral-800 dark:bg-neutral-900 dark:text-slate-300"
                    >
                        Esta versión ya está en uso. Para modificarla sin romper
                        la trazabilidad, usa “Crear versión” con un número
                        nuevo.
                    </div>

                    <ParametrosEditor
                        :model-value="valores"
                        :niveles-efectividad="
                            valores?.niveles_efectividad ?? nivelesEfectividad
                        "
                        :solo-lectura="!puedeEditar"
                    />
                </main>
            </div>
        </div>
    </AppLayout>
</template>
