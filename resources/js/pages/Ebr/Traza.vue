<script setup lang="ts">
import AppLayout from '@/layouts/AppLayout.vue';
import { riesgoClase } from '@/lib/ebr';
import { type BreadcrumbItem } from '@/types';
import { Head, router } from '@inertiajs/vue3';
import {
    AlertTriangle,
    ArrowLeft,
    Bug,
    ChevronRight,
    Download,
    FileJson,
    RefreshCw,
} from 'lucide-vue-next';
import { computed } from 'vue';

const props = defineProps<{
    ejercicio: any;
    categorias: any[];
    categoriaActual: string;
    traza: any | null;
    puedeEditar: boolean;
}>();

const breadcrumbs: BreadcrumbItem[] = [
    { title: 'EBR / Evaluación de Riesgos', href: '/ebr' },
    {
        title: `EBR ${props.ejercicio.anio}`,
        href: `/ebr/${props.ejercicio.id}`,
    },
    { title: 'Depuración', href: `/ebr/${props.ejercicio.id}/traza` },
];

const categoria = computed(
    () =>
        props.categorias.find((c) => c.clave === props.categoriaActual) ??
        props.categorias[0],
);

const resultado = computed(() => props.traza?.resultado ?? {});

function irCategoria(clave: string): void {
    router.get(
        `/ebr/${props.ejercicio.id}/traza`,
        { categoria: clave },
        { preserveState: true, preserveScroll: true },
    );
}

function urlDetalle(clave: string): string {
    return `/ebr/${props.ejercicio.id}/traza/${clave}/detalle`;
}

function valor(valor: any): string {
    if (valor === null || valor === undefined || valor === '') return '—';
    if (typeof valor === 'boolean') return valor ? 'Sí' : 'No';
    if (typeof valor === 'number') {
        return Number.isInteger(valor)
            ? valor.toLocaleString('es-MX')
            : valor.toLocaleString('es-MX', { maximumFractionDigits: 6 });
    }
    if (typeof valor === 'object') {
        return JSON.stringify(valor, null, 2);
    }

    return String(valor);
}

function columnas(filas: any[]): string[] {
    const keys = new Set<string>();
    filas.slice(0, 50).forEach((fila) => {
        if (fila && typeof fila === 'object') {
            Object.keys(fila).forEach((key) => keys.add(key));
        }
    });

    return Array.from(keys);
}

function esTabla(valor: any): boolean {
    return (
        Array.isArray(valor) &&
        valor.length > 0 &&
        typeof valor[0] === 'object' &&
        valor[0] !== null
    );
}

function etiqueta(valor: any): string {
    if (valor === null || valor === undefined || valor === '') return '—';

    return String(valor)
        .replaceAll('_', ' ')
        .replace(/\b\w/g, (letra) => letra.toUpperCase());
}

function claseResultado(): string {
    return riesgoClase(resultado.value.nivel ?? resultado.value.nivel_residual);
}
</script>

<template>
    <Head :title="`Depuración EBR ${ejercicio.anio}`" />
    <AppLayout :breadcrumbs="breadcrumbs">
        <div class="flex h-full flex-1 flex-col gap-6 p-4 md:p-6">
            <div
                class="flex flex-col gap-4 xl:flex-row xl:items-start xl:justify-between"
            >
                <div>
                    <div
                        class="flex items-center gap-2 text-sm font-medium text-emerald-600 dark:text-emerald-400"
                    >
                        <Bug class="h-4 w-4" /> Trazabilidad del cálculo
                    </div>
                    <h1
                        class="mt-1 text-2xl font-semibold text-slate-900 dark:text-slate-100"
                    >
                        Depuración EBR {{ ejercicio.anio }}
                    </h1>
                    <p class="mt-1 text-sm text-slate-500 dark:text-slate-400">
                        Paso a paso de cómo se obtuvo cada número, qué datos se
                        usaron y qué parámetros se aplicaron.
                    </p>
                    <p class="mt-2 text-xs text-slate-500 dark:text-slate-400">
                        Hash:
                        <span class="font-mono">{{
                            ejercicio.hash_calculo ?? '—'
                        }}</span>
                        · Versión de parámetros:
                        {{ ejercicio.parametros_version?.version ?? '—' }}
                        · Calculado:
                        {{ ejercicio.calculado_at ?? '—' }}
                    </p>
                </div>
                <div class="flex flex-wrap gap-2">
                    <a
                        :href="`/ebr/${ejercicio.id}`"
                        class="inline-flex items-center gap-2 rounded-lg border border-slate-300 px-3 py-2 text-sm font-semibold text-slate-700 hover:bg-slate-100 dark:border-neutral-700 dark:text-slate-200 dark:hover:bg-neutral-800"
                    >
                        <ArrowLeft class="h-4 w-4" /> Volver al EBR
                    </a>
                    <a
                        :href="`/ebr/${ejercicio.id}/traza/export`"
                        class="inline-flex items-center gap-2 rounded-lg border border-slate-300 px-3 py-2 text-sm font-semibold text-slate-700 hover:bg-slate-100 dark:border-neutral-700 dark:text-slate-200 dark:hover:bg-neutral-800"
                    >
                        <FileJson class="h-4 w-4" /> Exportar JSON
                    </a>
                </div>
            </div>

            <div
                v-if="ejercicio.requiere_recalculo"
                class="flex items-start gap-2 rounded-xl border border-amber-200 bg-amber-50 px-4 py-3 text-sm text-amber-800 dark:border-amber-500/30 dark:bg-amber-500/10 dark:text-amber-300"
            >
                <AlertTriangle class="mt-0.5 h-4 w-4 shrink-0" />
                Los parámetros se modificaron después del último cálculo.
                Recalcula el EBR para generar una traza con los valores
                vigentes.
            </div>

            <div class="grid gap-5 xl:grid-cols-[260px_1fr]">
                <aside class="space-y-2">
                    <button
                        v-for="cat in categorias"
                        :key="cat.clave"
                        class="flex w-full items-center justify-between gap-2 rounded-xl border px-3 py-3 text-left text-sm transition"
                        :class="
                            cat.clave === categoriaActual
                                ? 'border-emerald-300 bg-emerald-50 text-emerald-900 dark:border-emerald-500/40 dark:bg-emerald-500/10 dark:text-emerald-200'
                                : 'border-slate-200 bg-white text-slate-700 hover:bg-slate-50 dark:border-neutral-800 dark:bg-neutral-950 dark:text-slate-200 dark:hover:bg-neutral-900'
                        "
                        @click="irCategoria(cat.clave)"
                    >
                        <span class="flex-1">
                            <span class="block font-semibold">{{
                                cat.titulo
                            }}</span>
                            <span class="mt-0.5 block text-xs text-slate-500">
                                {{ cat.created_at ?? 'Sin calcular' }}
                            </span>
                        </span>
                        <span
                            v-if="!cat.disponible"
                            class="rounded-full bg-slate-100 px-2 py-0.5 text-[10px] font-medium text-slate-500 dark:bg-neutral-800"
                            >Sin traza</span
                        >
                        <ChevronRight v-else class="h-4 w-4 shrink-0" />
                    </button>
                </aside>

                <main class="min-w-0 space-y-5">
                    <div
                        v-if="!traza"
                        class="rounded-2xl border border-slate-200 bg-white p-8 text-center shadow-sm dark:border-neutral-800 dark:bg-neutral-950"
                    >
                        <Bug class="mx-auto h-8 w-8 text-slate-400" />
                        <p class="mt-3 font-semibold">
                            Esta categoría no tiene traza.
                        </p>
                        <p class="mt-1 text-sm text-slate-500">
                            Calcula el EBR para generarla. Los ejercicios
                            anteriores a esta versión no conservan la traza
                            hasta que se recalculen.
                        </p>
                        <button
                            v-if="puedeEditar"
                            class="mt-4 inline-flex items-center gap-2 rounded-lg bg-emerald-600 px-4 py-2 text-sm font-semibold text-white hover:bg-emerald-700"
                            @click="
                                router.post(`/ebr/${ejercicio.id}/calcular`)
                            "
                        >
                            <RefreshCw class="h-4 w-4" /> Recalcular
                        </button>
                    </div>

                    <template v-else>
                        <div
                            class="rounded-2xl border border-slate-200 bg-white p-5 shadow-sm dark:border-neutral-800 dark:bg-neutral-950"
                        >
                            <div
                                class="flex flex-wrap items-start justify-between gap-3"
                            >
                                <div>
                                    <h2 class="text-lg font-semibold">
                                        {{ categoria.titulo }}
                                    </h2>
                                    <p class="mt-1 text-xs text-slate-500">
                                        Actualizado
                                        {{ categoria.created_at ?? '—' }} ·
                                        {{ traza.pasos?.length ?? 0 }} pasos
                                    </p>
                                </div>
                                <div class="flex flex-wrap gap-2 text-xs">
                                    <span
                                        v-if="resultado.inherente !== undefined"
                                        class="rounded-full bg-slate-100 px-2.5 py-1 dark:bg-neutral-800"
                                    >
                                        Inherente
                                        {{ valor(resultado.inherente) }}
                                    </span>
                                    <span
                                        v-if="resultado.residual !== undefined"
                                        class="rounded-full bg-slate-100 px-2.5 py-1 dark:bg-neutral-800"
                                    >
                                        Residual {{ valor(resultado.residual) }}
                                    </span>
                                    <span
                                        v-if="
                                            resultado.residual_final !==
                                            undefined
                                        "
                                        class="rounded-full bg-slate-100 px-2.5 py-1 dark:bg-neutral-800"
                                    >
                                        Residual final
                                        {{ valor(resultado.residual_final) }}
                                    </span>
                                    <span
                                        v-if="resultado.nivel"
                                        class="rounded-full px-2.5 py-1 font-medium"
                                        :class="claseResultado()"
                                    >
                                        {{ resultado.nivel }}
                                    </span>
                                </div>
                            </div>
                            <div class="mt-4 flex flex-wrap gap-2">
                                <a
                                    v-if="traza.detalle?.disponible"
                                    :href="urlDetalle(categoriaActual)"
                                    class="inline-flex items-center gap-2 rounded-lg border border-slate-300 px-3 py-1.5 text-xs font-semibold hover:bg-slate-100 dark:border-neutral-700 dark:hover:bg-neutral-800"
                                >
                                    <Download class="h-3.5 w-3.5" />
                                    Descargar detalle CSV ({{
                                        traza.detalle.total_registros
                                    }}
                                    registros)
                                </a>
                                <span
                                    v-else
                                    class="rounded-lg bg-slate-100 px-3 py-1.5 text-xs text-slate-500 dark:bg-neutral-800"
                                >
                                    Sin detalle por registro
                                </span>
                            </div>
                        </div>

                        <details
                            v-for="(paso, indice) in traza.pasos"
                            :key="indice"
                            class="group rounded-2xl border border-slate-200 bg-white shadow-sm dark:border-neutral-800 dark:bg-neutral-950"
                            :open="indice === 0"
                        >
                            <summary
                                class="flex cursor-pointer list-none items-start gap-3 px-5 py-4"
                            >
                                <span
                                    class="mt-0.5 flex h-6 w-6 shrink-0 items-center justify-center rounded-full bg-slate-100 text-xs font-semibold text-slate-600 dark:bg-neutral-800 dark:text-slate-300"
                                >
                                    {{ indice + 1 }}
                                </span>
                                <span class="min-w-0 flex-1">
                                    <span
                                        class="flex flex-wrap items-center gap-2"
                                    >
                                        <span class="font-semibold">{{
                                            paso.titulo
                                        }}</span>
                                        <span
                                            class="rounded-full bg-slate-100 px-2 py-0.5 text-[10px] font-medium tracking-wide text-slate-500 uppercase dark:bg-neutral-800"
                                        >
                                            {{ paso.tipo }}
                                        </span>
                                    </span>
                                    <span
                                        class="mt-1 block text-sm text-slate-500"
                                    >
                                        {{ paso.descripcion }}
                                    </span>
                                </span>
                                <ChevronRight
                                    class="mt-1 h-4 w-4 shrink-0 text-slate-400 transition group-open:rotate-90"
                                />
                            </summary>

                            <div
                                class="space-y-4 border-t border-slate-100 px-5 py-4 dark:border-neutral-900"
                            >
                                <div
                                    v-if="
                                        paso.fuente &&
                                        Object.keys(paso.fuente).length
                                    "
                                    class="rounded-xl bg-slate-50 p-3 text-xs dark:bg-neutral-900"
                                >
                                    <div
                                        class="font-semibold text-slate-600 dark:text-slate-300"
                                    >
                                        Fuente de datos
                                    </div>
                                    <div class="mt-2 grid gap-2 sm:grid-cols-2">
                                        <div
                                            v-for="(dato, clave) in paso.fuente"
                                            :key="clave"
                                        >
                                            <span class="text-slate-400"
                                                >{{ etiqueta(clave) }}:</span
                                            >
                                            <span
                                                class="ml-1 font-mono text-slate-700 dark:text-slate-200"
                                                >{{ valor(dato) }}</span
                                            >
                                        </div>
                                    </div>
                                </div>

                                <div v-if="paso.formula">
                                    <div
                                        class="text-xs font-semibold tracking-wide text-slate-500 uppercase"
                                    >
                                        Fórmula
                                    </div>
                                    <pre
                                        class="mt-1 overflow-x-auto rounded-xl bg-slate-900 p-3 text-xs text-emerald-300"
                                        >{{ paso.formula }}</pre
                                    >
                                </div>

                                <div
                                    v-if="
                                        paso.entrada &&
                                        Object.keys(paso.entrada).length
                                    "
                                    class="grid gap-3 sm:grid-cols-2 xl:grid-cols-3"
                                >
                                    <div
                                        v-for="(dato, clave) in paso.entrada"
                                        :key="clave"
                                        class="rounded-xl border border-slate-100 p-3 dark:border-neutral-900"
                                    >
                                        <div
                                            class="text-[10px] tracking-wide text-slate-400 uppercase"
                                        >
                                            {{ etiqueta(clave) }}
                                        </div>
                                        <div class="mt-1 text-sm font-semibold">
                                            {{ valor(dato) }}
                                        </div>
                                    </div>
                                </div>

                                <div v-if="paso.calculo && paso.calculo.length">
                                    <div
                                        class="text-xs font-semibold tracking-wide text-slate-500 uppercase"
                                    >
                                        Cálculo
                                    </div>
                                    <div
                                        :class="
                                            esTabla(paso.calculo)
                                                ? 'overflow-x-auto'
                                                : ''
                                        "
                                        class="mt-2"
                                    >
                                        <table
                                            v-if="esTabla(paso.calculo)"
                                            class="min-w-full text-xs"
                                        >
                                            <thead
                                                class="text-left text-slate-500 uppercase"
                                            >
                                                <tr>
                                                    <th
                                                        v-for="col in columnas(
                                                            paso.calculo,
                                                        )"
                                                        :key="col"
                                                        class="border-b border-slate-200 px-2 py-1.5 dark:border-neutral-800"
                                                    >
                                                        {{ etiqueta(col) }}
                                                    </th>
                                                </tr>
                                            </thead>
                                            <tbody>
                                                <tr
                                                    v-for="(
                                                        fila, i
                                                    ) in paso.calculo"
                                                    :key="i"
                                                    class="border-b border-slate-100 dark:border-neutral-900"
                                                >
                                                    <td
                                                        v-for="col in columnas(
                                                            paso.calculo,
                                                        )"
                                                        :key="col"
                                                        class="max-w-[28rem] px-2 py-1.5 align-top"
                                                    >
                                                        <span
                                                            v-if="
                                                                esTabla(
                                                                    fila[col],
                                                                )
                                                            "
                                                            class="block font-mono text-[10px] whitespace-pre-wrap"
                                                            >{{
                                                                valor(fila[col])
                                                            }}</span
                                                        >
                                                        <span v-else>{{
                                                            valor(fila[col])
                                                        }}</span>
                                                    </td>
                                                </tr>
                                            </tbody>
                                        </table>
                                        <ul
                                            v-else
                                            class="list-disc space-y-1 pl-5 text-sm"
                                        >
                                            <li
                                                v-for="(
                                                    item, i
                                                ) in paso.calculo"
                                                :key="i"
                                            >
                                                {{ valor(item) }}
                                            </li>
                                        </ul>
                                    </div>
                                </div>

                                <div
                                    v-if="
                                        paso.salida &&
                                        Object.keys(paso.salida).length
                                    "
                                    class="grid gap-3 sm:grid-cols-2 xl:grid-cols-3"
                                >
                                    <div
                                        v-for="(dato, clave) in paso.salida"
                                        :key="clave"
                                        class="rounded-xl border border-emerald-100 bg-emerald-50/50 p-3 dark:border-emerald-500/20 dark:bg-emerald-500/5"
                                    >
                                        <div
                                            class="text-[10px] tracking-wide text-emerald-700 uppercase dark:text-emerald-300"
                                        >
                                            {{ etiqueta(clave) }}
                                        </div>
                                        <div class="mt-1 text-sm font-semibold">
                                            {{ valor(dato) }}
                                        </div>
                                    </div>
                                </div>

                                <div
                                    v-if="
                                        paso.parametros &&
                                        Object.keys(paso.parametros).length
                                    "
                                    class="rounded-xl border border-slate-100 p-3 dark:border-neutral-900"
                                >
                                    <div
                                        class="text-xs font-semibold tracking-wide text-slate-500 uppercase"
                                    >
                                        Parámetros aplicados
                                    </div>
                                    <pre
                                        class="mt-2 max-h-72 overflow-auto rounded-lg bg-slate-50 p-3 text-[11px] dark:bg-neutral-900"
                                        >{{ valor(paso.parametros) }}</pre
                                    >
                                </div>

                                <div v-if="paso.muestra && paso.muestra.length">
                                    <div
                                        class="text-xs font-semibold tracking-wide text-slate-500 uppercase"
                                    >
                                        Muestra de registros
                                    </div>
                                    <div class="mt-2 overflow-x-auto">
                                        <table class="min-w-full text-xs">
                                            <thead
                                                class="text-left text-slate-500 uppercase"
                                            >
                                                <tr>
                                                    <th
                                                        v-for="col in columnas(
                                                            paso.muestra,
                                                        )"
                                                        :key="col"
                                                        class="border-b border-slate-200 px-2 py-1.5 dark:border-neutral-800"
                                                    >
                                                        {{ etiqueta(col) }}
                                                    </th>
                                                </tr>
                                            </thead>
                                            <tbody>
                                                <tr
                                                    v-for="(
                                                        fila, i
                                                    ) in paso.muestra"
                                                    :key="i"
                                                    class="border-b border-slate-100 dark:border-neutral-900"
                                                >
                                                    <td
                                                        v-for="col in columnas(
                                                            paso.muestra,
                                                        )"
                                                        :key="col"
                                                        class="px-2 py-1.5"
                                                    >
                                                        {{ valor(fila[col]) }}
                                                    </td>
                                                </tr>
                                            </tbody>
                                        </table>
                                    </div>
                                </div>
                            </div>
                        </details>

                        <div
                            v-if="traza.detalle?.muestra?.length"
                            class="rounded-2xl border border-slate-200 bg-white p-5 shadow-sm dark:border-neutral-800 dark:bg-neutral-950"
                        >
                            <div
                                class="flex flex-wrap items-center justify-between gap-2"
                            >
                                <div>
                                    <h3 class="font-semibold">
                                        Detalle por registro
                                    </h3>
                                    <p class="text-xs text-slate-500">
                                        Muestra de los primeros
                                        {{ traza.detalle.muestra.length }}
                                        registros. El CSV contiene los
                                        {{ traza.detalle.total_registros }}.
                                    </p>
                                </div>
                                <a
                                    :href="urlDetalle(categoriaActual)"
                                    class="inline-flex items-center gap-2 rounded-lg bg-slate-900 px-3 py-1.5 text-xs font-semibold text-white hover:bg-slate-700 dark:bg-slate-100 dark:text-slate-900"
                                >
                                    <Download class="h-3.5 w-3.5" /> Descargar
                                    CSV
                                </a>
                            </div>
                            <div class="mt-3 overflow-x-auto">
                                <table class="min-w-full text-xs">
                                    <thead
                                        class="text-left text-slate-500 uppercase"
                                    >
                                        <tr>
                                            <th
                                                v-for="col in traza.detalle
                                                    .columnas"
                                                :key="col"
                                                class="border-b border-slate-200 px-2 py-1.5 dark:border-neutral-800"
                                            >
                                                {{ etiqueta(col) }}
                                            </th>
                                        </tr>
                                    </thead>
                                    <tbody>
                                        <tr
                                            v-for="(fila, i) in traza.detalle
                                                .muestra"
                                            :key="i"
                                            class="border-b border-slate-100 dark:border-neutral-900"
                                        >
                                            <td
                                                v-for="col in traza.detalle
                                                    .columnas"
                                                :key="col"
                                                class="px-2 py-1.5"
                                            >
                                                {{ valor(fila[col]) }}
                                            </td>
                                        </tr>
                                    </tbody>
                                </table>
                            </div>
                        </div>
                    </template>
                </main>
            </div>
        </div>
    </AppLayout>
</template>
