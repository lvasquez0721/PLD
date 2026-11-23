<script setup lang="ts">
import { computed } from 'vue';

const props = defineProps<{
    modelValue: any;
    nivelesEfectividad?: Record<string, number>;
    soloLectura?: boolean;
}>();

const valores = computed(() => props.modelValue);

const niveles = computed(
    () =>
        props.nivelesEfectividad ??
        valores.value?.niveles_efectividad ?? {
            Informal: 0.25,
            Estandarizado: 0.5,
            Monitoreado: 0.75,
            Optimizado: 1,
        },
);

const pesosInstitucion = [
    { clave: 'productos', etiqueta: 'Productos y Servicios' },
    { clave: 'clientes', etiqueta: 'Clientes' },
    { clave: 'geografia', etiqueta: 'Países y Áreas Geográficas' },
    { clave: 'canales', etiqueta: 'Canales de Envío y Distribución' },
    { clave: 'transacciones', etiqueta: 'Transacciones' },
];

const categoriasPld = computed(() =>
    Object.keys(valores.value?.categorias_pld ?? {}),
);

function numero(evento: Event): number {
    const valor = Number((evento.target as HTMLInputElement).value);

    return Number.isFinite(valor) ? valor : 0;
}

function setPorcentaje(objeto: any, clave: string, evento: Event): void {
    if (!objeto) return;
    objeto[clave] = numero(evento) / 100;
}

function setNumero(objeto: any, clave: string, evento: Event): void {
    if (!objeto) return;
    objeto[clave] = numero(evento);
}

function setEscala(arreglo: any[], indice: number, evento: Event): void {
    if (!Array.isArray(arreglo)) return;
    arreglo[indice] = numero(evento);
}

function setPuntaje(
    objeto: any,
    grupo: string,
    indice: number,
    evento: Event,
): void {
    if (!objeto?.[grupo]) return;
    objeto[grupo][indice] = numero(evento);
}

function pct(valor: any): string {
    return (Number(valor ?? 0) * 100).toFixed(2);
}

function efectoMitigante(mitigante: any): number {
    const nivel = mitigante?.nivel ?? 'Optimizado';

    return Number(mitigante?.max ?? 0) * Number(niveles.value[nivel] ?? 1);
}

function totalEntidad(): number {
    return (valores.value?.mitigantes ?? [])
        .filter((m: any) => m.scope === 'entidad')
        .reduce((total: number, m: any) => total + efectoMitigante(m), 0);
}
</script>

<template>
    <div v-if="valores" class="space-y-5">
        <section
            class="rounded-2xl border border-slate-200 bg-white p-5 shadow-sm dark:border-neutral-800 dark:bg-neutral-950"
        >
            <h3 class="font-semibold">Pesos institucionales</h3>
            <p class="mt-1 text-xs text-slate-500">
                Definen cuánto aporta cada elemento al riesgo inherente y
                residual de la institución. Deben sumar 100%.
            </p>
            <div class="mt-4 grid gap-3 sm:grid-cols-2 xl:grid-cols-3">
                <label
                    v-for="peso in pesosInstitucion"
                    :key="peso.clave"
                    class="text-sm"
                >
                    <span class="text-slate-600 dark:text-slate-300">{{
                        peso.etiqueta
                    }}</span>
                    <div class="mt-1 flex items-center gap-2">
                        <input
                            type="number"
                            min="0"
                            max="100"
                            step="0.01"
                            class="w-full rounded-lg border border-slate-300 px-3 py-2 dark:border-neutral-700 dark:bg-neutral-900"
                            :value="
                                pct(valores.institucion?.pesos?.[peso.clave])
                            "
                            :disabled="soloLectura"
                            @input="
                                setPorcentaje(
                                    valores.institucion.pesos,
                                    peso.clave,
                                    $event,
                                )
                            "
                        />
                        <span class="text-xs text-slate-400">%</span>
                    </div>
                </label>
            </div>
        </section>

        <section
            class="rounded-2xl border border-slate-200 bg-white p-5 shadow-sm dark:border-neutral-800 dark:bg-neutral-950"
        >
            <h3 class="font-semibold">Productos y Servicios</h3>
            <div class="mt-4 grid gap-3 sm:grid-cols-2">
                <label class="text-sm">
                    <span class="text-slate-600 dark:text-slate-300"
                        >Offset del elemento</span
                    >
                    <input
                        type="number"
                        min="0"
                        max="5"
                        step="0.01"
                        class="mt-1 w-full rounded-lg border border-slate-300 px-3 py-2 dark:border-neutral-700 dark:bg-neutral-900"
                        :value="valores.productos?.offset ?? 0"
                        :disabled="soloLectura"
                        @input="setNumero(valores.productos, 'offset', $event)"
                    />
                </label>
            </div>
            <div class="mt-4 overflow-x-auto">
                <table class="min-w-full text-sm">
                    <thead class="text-left text-xs text-slate-500 uppercase">
                        <tr>
                            <th class="px-2 py-2">Indicador</th>
                            <th class="px-2 py-2">Peso %</th>
                        </tr>
                    </thead>
                    <tbody>
                        <tr
                            v-for="indicador in valores.productos
                                ?.indicadores ?? []"
                            :key="indicador.codigo"
                            class="border-t border-slate-100 dark:border-neutral-900"
                        >
                            <td class="px-2 py-2">
                                {{ indicador.codigo }} · {{ indicador.nombre }}
                            </td>
                            <td class="px-2 py-2">
                                <input
                                    type="number"
                                    min="0"
                                    max="100"
                                    step="0.01"
                                    class="w-24 rounded-lg border border-slate-300 px-2 py-1 dark:border-neutral-700 dark:bg-neutral-900"
                                    :value="pct(indicador.peso)"
                                    :disabled="soloLectura"
                                    @input="
                                        setPorcentaje(indicador, 'peso', $event)
                                    "
                                />
                            </td>
                        </tr>
                    </tbody>
                </table>
            </div>
            <div class="mt-4 overflow-x-auto">
                <table class="min-w-full text-sm">
                    <thead class="text-left text-xs text-slate-500 uppercase">
                        <tr>
                            <th class="px-2 py-2">Grupo / indicador</th>
                            <th
                                v-for="(indicador, indice) in valores.productos
                                    ?.indicadores ?? []"
                                :key="indicador.codigo"
                                class="px-2 py-2"
                            >
                                {{ indicador.codigo }}
                            </th>
                        </tr>
                    </thead>
                    <tbody>
                        <tr
                            v-for="grupo in Object.keys(
                                valores.productos?.puntajes ?? {},
                            )"
                            :key="grupo"
                            class="border-t border-slate-100 dark:border-neutral-900"
                        >
                            <td class="px-2 py-2">{{ grupo }}</td>
                            <td
                                v-for="(indicador, indice) in valores.productos
                                    ?.indicadores ?? []"
                                :key="indicador.codigo"
                                class="px-2 py-2"
                            >
                                <input
                                    type="number"
                                    min="0"
                                    max="5"
                                    step="0.1"
                                    class="w-20 rounded-lg border border-slate-300 px-2 py-1 dark:border-neutral-700 dark:bg-neutral-900"
                                    :value="
                                        valores.productos.puntajes[grupo]?.[
                                            indice
                                        ] ?? 0
                                    "
                                    :disabled="soloLectura"
                                    @input="
                                        setPuntaje(
                                            valores.productos.puntajes,
                                            grupo,
                                            indice,
                                            $event,
                                        )
                                    "
                                />
                            </td>
                        </tr>
                    </tbody>
                </table>
            </div>
        </section>

        <section
            v-for="tipo in ['pf', 'pm']"
            :key="tipo"
            class="rounded-2xl border border-slate-200 bg-white p-5 shadow-sm dark:border-neutral-800 dark:bg-neutral-950"
        >
            <h3 class="font-semibold">
                Clientes ·
                {{ tipo === 'pf' ? 'Personas Físicas' : 'Personas Morales' }}
            </h3>
            <div class="mt-4 grid gap-3 sm:grid-cols-2">
                <label class="text-sm">
                    <span class="text-slate-600 dark:text-slate-300"
                        >Offset del tipo</span
                    >
                    <input
                        type="number"
                        min="0"
                        max="5"
                        step="0.01"
                        class="mt-1 w-full rounded-lg border border-slate-300 px-3 py-2 dark:border-neutral-700 dark:bg-neutral-900"
                        :value="valores.clientes?.[tipo]?.offset ?? 0"
                        :disabled="soloLectura"
                        @input="
                            setNumero(valores.clientes[tipo], 'offset', $event)
                        "
                    />
                </label>
            </div>
            <div class="mt-4 space-y-3">
                <div
                    v-for="indicador in valores.clientes?.[tipo]?.indicadores ??
                    []"
                    :key="indicador.clave"
                    class="rounded-xl border border-slate-100 p-3 dark:border-neutral-900"
                >
                    <div class="flex flex-wrap items-center gap-3">
                        <span class="text-sm font-medium"
                            >{{ indicador.codigo }} ·
                            {{ indicador.nombre }}</span
                        >
                        <label class="text-xs text-slate-500">
                            Peso
                            <input
                                type="number"
                                min="0"
                                max="100"
                                step="0.01"
                                class="ml-2 w-20 rounded-lg border border-slate-300 px-2 py-1 dark:border-neutral-700 dark:bg-neutral-900"
                                :value="pct(indicador.peso)"
                                :disabled="soloLectura"
                                @input="
                                    setPorcentaje(indicador, 'peso', $event)
                                "
                            />
                            %
                        </label>
                    </div>
                    <div class="mt-2 flex flex-wrap gap-2">
                        <label
                            v-for="(puntaje, indice) in indicador.escala ?? []"
                            :key="indice"
                            class="text-xs text-slate-500"
                        >
                            Escala {{ indice + 1 }}
                            <input
                                type="number"
                                min="0"
                                max="5"
                                step="0.1"
                                class="ml-1 w-16 rounded-lg border border-slate-300 px-2 py-1 dark:border-neutral-700 dark:bg-neutral-900"
                                :value="puntaje"
                                :disabled="soloLectura"
                                @input="
                                    setEscala(indicador.escala, indice, $event)
                                "
                            />
                        </label>
                    </div>
                </div>
            </div>
        </section>

        <section
            class="rounded-2xl border border-slate-200 bg-white p-5 shadow-sm dark:border-neutral-800 dark:bg-neutral-950"
        >
            <h3 class="font-semibold">Países y Áreas Geográficas</h3>
            <div class="mt-4 grid gap-3 sm:grid-cols-2">
                <label
                    v-for="indicador in valores.geografia?.estados
                        ?.indicadores ?? []"
                    :key="indicador.codigo"
                    class="text-sm"
                >
                    <span class="text-slate-600 dark:text-slate-300"
                        >{{ indicador.codigo }} · {{ indicador.nombre }}</span
                    >
                    <div class="mt-1 flex items-center gap-2">
                        <input
                            type="number"
                            min="0"
                            max="100"
                            step="0.01"
                            class="w-full rounded-lg border border-slate-300 px-3 py-2 dark:border-neutral-700 dark:bg-neutral-900"
                            :value="pct(indicador.peso)"
                            :disabled="soloLectura"
                            @input="setPorcentaje(indicador, 'peso', $event)"
                        />
                        <span class="text-xs text-slate-400">%</span>
                    </div>
                </label>
            </div>
        </section>

        <section
            class="rounded-2xl border border-slate-200 bg-white p-5 shadow-sm dark:border-neutral-800 dark:bg-neutral-950"
        >
            <h3 class="font-semibold">Canales de Envío y Distribución</h3>
            <div class="mt-4 grid gap-3 sm:grid-cols-2">
                <label class="text-sm">
                    <span class="text-slate-600 dark:text-slate-300"
                        >Offset del elemento</span
                    >
                    <input
                        type="number"
                        min="0"
                        max="5"
                        step="0.01"
                        class="mt-1 w-full rounded-lg border border-slate-300 px-3 py-2 dark:border-neutral-700 dark:bg-neutral-900"
                        :value="valores.canales?.offset ?? 0"
                        :disabled="soloLectura"
                        @input="setNumero(valores.canales, 'offset', $event)"
                    />
                </label>
            </div>
            <div class="mt-4 overflow-x-auto">
                <table class="min-w-full text-sm">
                    <thead class="text-left text-xs text-slate-500 uppercase">
                        <tr>
                            <th class="px-2 py-2">Indicador</th>
                            <th class="px-2 py-2">Peso %</th>
                        </tr>
                    </thead>
                    <tbody>
                        <tr
                            v-for="indicador in valores.canales?.indicadores ??
                            []"
                            :key="indicador.codigo"
                            class="border-t border-slate-100 dark:border-neutral-900"
                        >
                            <td class="px-2 py-2">
                                {{ indicador.codigo }} · {{ indicador.nombre }}
                            </td>
                            <td class="px-2 py-2">
                                <input
                                    type="number"
                                    min="0"
                                    max="100"
                                    step="0.01"
                                    class="w-24 rounded-lg border border-slate-300 px-2 py-1 dark:border-neutral-700 dark:bg-neutral-900"
                                    :value="pct(indicador.peso)"
                                    :disabled="soloLectura"
                                    @input="
                                        setPorcentaje(indicador, 'peso', $event)
                                    "
                                />
                            </td>
                        </tr>
                    </tbody>
                </table>
            </div>
            <div class="mt-4 overflow-x-auto">
                <table class="min-w-full text-sm">
                    <thead class="text-left text-xs text-slate-500 uppercase">
                        <tr>
                            <th class="px-2 py-2">Canal / indicador</th>
                            <th
                                v-for="(indicador, indice) in valores.canales
                                    ?.indicadores ?? []"
                                :key="indicador.codigo"
                                class="px-2 py-2"
                            >
                                {{ indicador.codigo }}
                            </th>
                        </tr>
                    </thead>
                    <tbody>
                        <tr
                            v-for="grupo in Object.keys(
                                valores.canales?.puntajes ?? {},
                            )"
                            :key="grupo"
                            class="border-t border-slate-100 dark:border-neutral-900"
                        >
                            <td class="px-2 py-2">{{ grupo }}</td>
                            <td
                                v-for="(indicador, indice) in valores.canales
                                    ?.indicadores ?? []"
                                :key="indicador.codigo"
                                class="px-2 py-2"
                            >
                                <input
                                    type="number"
                                    min="0"
                                    max="5"
                                    step="0.1"
                                    class="w-20 rounded-lg border border-slate-300 px-2 py-1 dark:border-neutral-700 dark:bg-neutral-900"
                                    :value="
                                        valores.canales.puntajes[grupo]?.[
                                            indice
                                        ] ?? 0
                                    "
                                    :disabled="soloLectura"
                                    @input="
                                        setPuntaje(
                                            valores.canales.puntajes,
                                            grupo,
                                            indice,
                                            $event,
                                        )
                                    "
                                />
                            </td>
                        </tr>
                    </tbody>
                </table>
            </div>
        </section>

        <section
            class="rounded-2xl border border-slate-200 bg-white p-5 shadow-sm dark:border-neutral-800 dark:bg-neutral-950"
        >
            <h3 class="font-semibold">Transacciones</h3>
            <div class="mt-4 grid gap-3 sm:grid-cols-2">
                <label class="text-sm">
                    <span class="text-slate-600 dark:text-slate-300"
                        >Denominador de alertas</span
                    >
                    <div class="mt-1 flex items-center gap-2">
                        <input
                            type="number"
                            min="0"
                            max="100"
                            step="0.01"
                            class="w-full rounded-lg border border-slate-300 px-3 py-2 dark:border-neutral-700 dark:bg-neutral-900"
                            :value="
                                pct(valores.transacciones?.denominador_alertas)
                            "
                            :disabled="soloLectura"
                            @input="
                                setPorcentaje(
                                    valores.transacciones,
                                    'denominador_alertas',
                                    $event,
                                )
                            "
                        />
                        <span class="text-xs text-slate-400">%</span>
                    </div>
                </label>
            </div>
            <div class="mt-4 overflow-x-auto">
                <table class="min-w-full text-sm">
                    <thead class="text-left text-xs text-slate-500 uppercase">
                        <tr>
                            <th class="px-2 py-2">Indicador</th>
                            <th class="px-2 py-2">Puntaje</th>
                        </tr>
                    </thead>
                    <tbody>
                        <tr
                            v-for="indicador in valores.transacciones
                                ?.indicadores ?? []"
                            :key="indicador.codigo"
                            class="border-t border-slate-100 dark:border-neutral-900"
                        >
                            <td class="px-2 py-2">
                                {{ indicador.codigo }} · {{ indicador.nombre }}
                            </td>
                            <td class="px-2 py-2">
                                <input
                                    type="number"
                                    min="0"
                                    max="5"
                                    step="0.1"
                                    class="w-20 rounded-lg border border-slate-300 px-2 py-1 dark:border-neutral-700 dark:bg-neutral-900"
                                    :value="indicador.puntaje ?? 0"
                                    :disabled="soloLectura"
                                    @input="
                                        setNumero(indicador, 'puntaje', $event)
                                    "
                                />
                            </td>
                        </tr>
                    </tbody>
                </table>
            </div>
        </section>

        <section
            class="rounded-2xl border border-slate-200 bg-white p-5 shadow-sm dark:border-neutral-800 dark:bg-neutral-950"
        >
            <div class="flex flex-wrap items-center justify-between gap-2">
                <div>
                    <h3 class="font-semibold">Mitigantes</h3>
                    <p class="text-xs text-slate-500">
                        Nombre y alcance son fijos. Puedes editar el máximo y el
                        nivel de efectividad.
                    </p>
                </div>
                <div class="text-sm">
                    <span class="text-slate-500">Total entidad: </span>
                    <span class="font-semibold">{{ pct(totalEntidad()) }}</span>
                </div>
            </div>
            <div class="mt-4 overflow-x-auto">
                <table class="min-w-full text-sm">
                    <thead class="text-left text-xs text-slate-500 uppercase">
                        <tr>
                            <th class="px-2 py-2">Mitigante</th>
                            <th class="px-2 py-2">Alcance</th>
                            <th class="px-2 py-2">Máx. %</th>
                            <th class="px-2 py-2">Nivel</th>
                            <th class="px-2 py-2">Efecto</th>
                        </tr>
                    </thead>
                    <tbody>
                        <tr
                            v-for="mitigante in valores.mitigantes ?? []"
                            :key="mitigante.id"
                            class="border-t border-slate-100 dark:border-neutral-900"
                        >
                            <td class="px-2 py-2">{{ mitigante.nombre }}</td>
                            <td class="px-2 py-2 text-xs text-slate-500">
                                {{ mitigante.scope }}
                            </td>
                            <td class="px-2 py-2">
                                <input
                                    type="number"
                                    min="0"
                                    max="100"
                                    step="0.01"
                                    class="w-24 rounded-lg border border-slate-300 px-2 py-1 dark:border-neutral-700 dark:bg-neutral-900"
                                    :value="pct(mitigante.max)"
                                    :disabled="soloLectura"
                                    @input="
                                        setPorcentaje(mitigante, 'max', $event)
                                    "
                                />
                            </td>
                            <td class="px-2 py-2">
                                <select
                                    v-model="mitigante.nivel"
                                    class="rounded-lg border border-slate-300 px-2 py-1 dark:border-neutral-700 dark:bg-neutral-900"
                                    :disabled="soloLectura"
                                >
                                    <option
                                        v-for="(valor, nivel) in niveles"
                                        :key="nivel"
                                        :value="nivel"
                                    >
                                        {{ nivel }} ({{ pct(valor) }})
                                    </option>
                                </select>
                            </td>
                            <td class="px-2 py-2 font-medium">
                                {{ pct(efectoMitigante(mitigante)) }}
                            </td>
                        </tr>
                    </tbody>
                </table>
            </div>
        </section>

        <section
            class="rounded-2xl border border-slate-200 bg-white p-5 shadow-sm dark:border-neutral-800 dark:bg-neutral-950"
        >
            <h3 class="font-semibold">Escala de niveles y efectividad</h3>
            <div class="mt-4 grid gap-3 sm:grid-cols-2 xl:grid-cols-4">
                <label
                    v-for="(valor, clave) in valores.escala ?? {}"
                    :key="clave"
                    class="text-sm"
                >
                    <span class="text-slate-600 dark:text-slate-300"
                        >Escala {{ clave }}</span
                    >
                    <input
                        type="number"
                        min="0"
                        max="5"
                        step="0.01"
                        class="mt-1 w-full rounded-lg border border-slate-300 px-3 py-2 dark:border-neutral-700 dark:bg-neutral-900"
                        :value="valor"
                        :disabled="soloLectura"
                        @input="setNumero(valores.escala, clave, $event)"
                    />
                </label>
                <label
                    v-for="(valor, clave) in valores.niveles_efectividad ??
                    niveles"
                    :key="clave"
                    class="text-sm"
                >
                    <span class="text-slate-600 dark:text-slate-300">{{
                        clave
                    }}</span>
                    <div class="mt-1 flex items-center gap-2">
                        <input
                            type="number"
                            min="0"
                            max="100"
                            step="0.01"
                            class="w-full rounded-lg border border-slate-300 px-3 py-2 dark:border-neutral-700 dark:bg-neutral-900"
                            :value="pct(valor)"
                            :disabled="soloLectura"
                            @input="
                                setPorcentaje(
                                    valores.niveles_efectividad,
                                    clave,
                                    $event,
                                )
                            "
                        />
                        <span class="text-xs text-slate-400">%</span>
                    </div>
                </label>
            </div>
        </section>

        <section
            class="rounded-2xl border border-slate-200 bg-white p-5 shadow-sm dark:border-neutral-800 dark:bg-neutral-950"
        >
            <h3 class="font-semibold">Categorías PLD</h3>
            <p class="mt-1 text-xs text-slate-500">
                Puntaje asociado a la categoría de listas de riesgo del cliente.
            </p>
            <div class="mt-4 grid gap-3 sm:grid-cols-2 xl:grid-cols-4">
                <label
                    v-for="categoria in categoriasPld"
                    :key="categoria"
                    class="text-sm"
                >
                    <span class="text-slate-600 dark:text-slate-300">{{
                        categoria
                    }}</span>
                    <input
                        type="number"
                        min="0"
                        max="5"
                        step="0.1"
                        class="mt-1 w-full rounded-lg border border-slate-300 px-3 py-2 dark:border-neutral-700 dark:bg-neutral-900"
                        :value="valores.categorias_pld[categoria]"
                        :disabled="soloLectura"
                        @input="
                            setNumero(valores.categorias_pld, categoria, $event)
                        "
                    />
                </label>
            </div>
        </section>
    </div>
</template>
