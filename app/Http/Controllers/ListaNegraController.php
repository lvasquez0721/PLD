<?php

namespace App\Http\Controllers;

use App\Models\Clientes\TbClientes;
use App\Models\ListasBloqueadas\LogListaNegraCNSF;
use App\Models\ListasBloqueadas\TbControlOficios;
use App\Models\ListasBloqueadas\TbListasNegraCNSF;
use App\Services\ListasNegras\AnalizadorListasNegras;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Storage;
use Inertia\Inertia;

class ListaNegraController extends Controller
{
    /* Listar registros con filtros y paginación */
    public function index(Request $request)
    {
        // Puedes agregar filtros opcionales si los envías desde el frontend
        $buscar = $request->input('buscar');
        $acuerdo = $request->input('acuerdo'); // NUEVO: filtro por acuerdo
        $perPage = $request->input('perPage', 10);

        // Obtener los registros
        $listas = TbListasNegraCNSF::select(
            'IDRegistroListaCNSF',
            'Nombre',
            'RFC',
            'CURP',
            'FechaNacimiento',
            'Pais',
            'Observaciones',
            'Acuerdo'
        )
            ->with(['oficios' => function ($query) {
                // Traer TODOS los oficios ordenados del más reciente al más antiguo
                $query->orderBy('TimeStampArchivo', 'desc');
            }])
            ->when($buscar, function ($query, $buscar) {
                $query->where('Nombre', 'LIKE', "%{$buscar}%")
                    ->orWhere('RFC', 'LIKE', "%{$buscar}%");
            })
            ->when($acuerdo, function ($query, $acuerdo) {
                $query->where('Acuerdo', 'LIKE', "%{$acuerdo}%");
            })
            ->orderBy('IDRegistroListaCNSF', 'DESC')
            ->get()
            ->map(function ($item) {
                // Transformar para incluir el array de oficios
                $item->oficios_list = $item->oficios->map(function ($oficio) {
                    // Mapear cada oficio con sus datos
                    $accionTexto = '';
                    switch ($oficio->IDAccion) {
                        case 1: $accionTexto = 'Actualización';
                            break;
                        case 2: $accionTexto = 'Eliminación';
                            break;
                        case 3: $accionTexto = 'Alta';
                            break;
                        default: $accionTexto = 'Desconocido';
                    }

                    return [
                        'id' => $oficio->IDControlOficios,
                        'nombre' => $oficio->Archivo,
                        'path' => $oficio->PathArchivo,
                        'fecha' => $oficio->TimeStampArchivo,
                        'accion' => $accionTexto,
                        'accion_id' => $oficio->IDAccion,
                    ];
                });
                // También mantener el campo 'Oficio' por compatibilidad (el más reciente)
                $item->Oficio = $item->oficios->isNotEmpty() ? $item->oficios->first()->Archivo : null;
                $item->total_oficios = $item->oficios->count();

                unset($item->oficios); // Eliminar la relación original

                return $item;
            });

        // Enviar datos a Vue
        return Inertia::render('ListaNegra/Index', [
            'listas' => $listas,
            'filters' => [
                'buscar' => $buscar,
                'acuerdo' => $acuerdo,
                'perPage' => $perPage,
            ],
        ]);
    }

    // Obtener los oficios de un registro específico
    public function getOficios($id)
    {
        try {
            $oficios = TbControlOficios::where('IDListaN', $id)
                ->orderBy('TimeStampArchivo', 'desc')
                ->get()
                ->map(function ($oficio) {
                    $accionTexto = '';
                    switch ($oficio->IDAccion) {
                        case 1: $accionTexto = 'Actualización';
                            break;
                        case 2: $accionTexto = 'Eliminación';
                            break;
                        case 3: $accionTexto = 'Alta';
                            break;
                        default: $accionTexto = 'Desconocido';
                    }

                    // Limpiar la ruta para que sea accesible desde /storage
                    $rutaLimpia = $oficio->PathArchivo;
                    // Si tiene 'public/' al inicio, lo removemos
                    $rutaLimpia = str_replace('public/', '', $rutaLimpia);
                    // Si tiene 'storage/' al inicio, lo removemos
                    $rutaLimpia = str_replace('storage/', '', $rutaLimpia);

                    return [
                        'id' => $oficio->IDControlOficios,
                        'nombre' => $oficio->Archivo,
                        'path' => $rutaLimpia,
                        'fecha' => $oficio->TimeStampArchivo,
                        'accion' => $accionTexto,
                        'accion_id' => $oficio->IDAccion,
                    ];
                });

            return response()->json([
                'success' => true,
                'oficios' => $oficios,
            ]);
        } catch (\Exception $e) {
            Log::error('Error getOficios: '.$e->getMessage());

            return response()->json([
                'success' => false,
                'message' => 'Error al obtener los oficios: '.$e->getMessage(),
            ], 500);
        }
    }

    public function exportCsv(Request $request)
    {
        try {
            $buscar = $request->input('buscar');
            $acuerdo = $request->input('acuerdo');

            $query = TbListasNegraCNSF::select(
                'IDRegistroListaCNSF',
                'Nombre',
                'RFC',
                'CURP',
                'FechaNacimiento',
                'Pais',
                'Observaciones',
                'Acuerdo'
            )
                ->when($buscar, function ($query, $buscar) {
                    $query->where('Nombre', 'LIKE', "%{$buscar}%")
                        ->orWhere('RFC', 'LIKE', "%{$buscar}%");
                })
                ->orderBy('IDRegistroListaCNSF', 'DESC')
                ->when($buscar, function ($query, $buscar) {
                    $query->where('Nombre', 'LIKE', "%{$buscar}%")
                        ->orWhere('RFC', 'LIKE', "%{$buscar}%");
                })
                ->when($acuerdo, function ($query, $acuerdo) {
                    $query->where('Acuerdo', 'LIKE', "%{$acuerdo}%");
                })
                ->orderBy('IDRegistroListaCNSF', 'DESC');

            $listas = $query->get();

            if ($listas->isEmpty()) {
                return redirect()->back()->with('error', 'No hay datos para exportar.');
            }

            $fileName = 'lista_negra_cnsf_'.date('Ymd_His').'.csv';

            $headers = [
                'Content-Type' => 'text/csv; charset=UTF-8',
                'Content-Disposition' => 'attachment; filename="'.$fileName.'"',
            ];

            $callback = function () use ($listas) {
                $file = fopen('php://output', 'w');
                // Añadir BOM para que Excel reconozca UTF-8
                fprintf($file, chr(0xEF).chr(0xBB).chr(0xBF));

                // Definir encabezados personalizados
                fputcsv($file, [
                    'ID',
                    'Nombre',
                    'RFC',
                    'CURP',
                    'Fecha Nacimiento',
                    'País',
                    'País',
                    'Observaciones',
                    'Acuerdo',
                ]);

                foreach ($listas as $item) {
                    fputcsv($file, [
                        $item->IDRegistroListaCNSF,
                        $item->Nombre,
                        $item->RFC,
                        $item->CURP,
                        $item->FechaNacimiento,
                        $item->Pais,
                        $item->Pais,
                        $item->Observaciones,
                        $item->Acuerdo,
                    ]);
                }
                fclose($file);
            };

            return response()->stream($callback, 200, $headers);

        } catch (\Exception $e) {
            Log::error('Error Export CSV: '.$e->getMessage());

            return redirect()->back()->with('error', 'Ocurrió un error al exportar el CSV.');
        }
    }

    public function insert(Request $request)
    {
        // dd($request->all()); // Muestra todos los datos del request
        try {
            $user = Auth::user(); // Obtener el usuario autenticado

            $request->validate([
                'nombre' => 'required|string|max:255',
                'rfc' => 'required|string|max:13',
                'curp' => 'required|string|max:18',
                'fecha_nacimiento' => 'required|date',
                'pais' => 'required|string|max:255',
                'archivo' => 'required|file|mimes:pdf',
                'observaciones' => 'nullable|string',
                'acuerdo' => 'nullable|string',
            ]);

            DB::beginTransaction();

            $rutaArchivo = null;
            // Si viene archivo, obtenemos su nombre SIN guardarlo aún
            if ($request->hasFile('archivo')) {
                $file = $request->file('archivo');
                $rutaArchivo = time().'_'.$file->getClientOriginalName();
            }

            // 1. Insertar registro principal
            $lista = TbListasNegraCNSF::create([
                'Nombre' => $request->nombre,
                'Direccion' => '',
                'RFC' => $request->rfc,
                'CURP' => $request->curp,
                'FechaNacimiento' => $request->fecha_nacimiento,
                'Pais' => $request->pais,
                'OficiosRelacionados' => $rutaArchivo,
                'Observaciones' => $request->observaciones,
                'Acuerdo' => $request->acuerdo,
                'UsuarioAlta' => $user->usuario ? $user->usuario : 'Sistema',
                'TimeStampAlta' => now(),
                'UsuarioModif' => null,
                'TimeStampModif' => now(),
            ]);

            $idLista = $lista->IDRegistroListaCNSF;

            // 2. Guardar oficio relacionado
            if ($request->hasFile('archivo')) {
                $okOficio = $this->oficiosCNSF($request, $idLista, 3); // 3 = insertar
                if (! $okOficio) {
                    DB::rollBack();

                    return redirect()->back()->with('error', 'No se pudo guardar el oficio.');
                }
            }

            DB::commit();

            return redirect()->back()->with('success', 'Registro agregado correctamente.');

        } catch (\Exception $e) {
            DB::rollBack();
            Log::error($e->getMessage());

            return redirect()->back()->with('error', 'Ocurrió un error'.$e->getMessage());

        }
    }

    public function update(Request $request, $id)
    {
        try {
            $user = Auth::user(); // Obtener el usuario autenticado

            $request->validate([
                'nombre' => 'required|string|max:255',
                'rfc' => 'required|string|max:13',
                'curp' => 'required|string|max:18',
                'fecha_nacimiento' => 'required|date',
                'pais' => 'required|string|max:255',
                'archivo' => 'required|file|mimes:pdf',
                'observaciones' => 'nullable|string',
                'acuerdo' => 'nullable|string',
            ]);

            DB::beginTransaction();

            $lista = TbListasNegraCNSF::findOrFail($id);

            if ($request->hasFile('archivo')) {
                $okOficio = $this->oficiosCNSF($request, $id, 1); // acción 1 = update

                if (! $okOficio) {
                    DB::rollBack();

                    return redirect()->back()->with('error', 'No se pudo guardar el oficio.');
                }
            }

            $okBitacora = $this->guardarBitacora($id, 1);

            if (! $okBitacora) {
                DB::rollBack();

                return redirect()->back()->with('error', 'No se pudo guardar la bitácora.');
            }

            $lista->update([
                'Nombre' => $request->nombre,
                'RFC' => $request->rfc,
                'CURP' => $request->curp,
                'FechaNacimiento' => $request->fecha_nacimiento,
                'Pais' => $request->pais,
                'Observaciones' => $request->observaciones,
                'Acuerdo' => $request->acuerdo,
                'UsuarioModif' => $user->usuario ? $user->usuario : 'Sistema',
                'TimeStampModif' => now(),
            ]);

            DB::commit();

            return redirect()->back()->with('success', 'Registro actualizado correctamente.');

        } catch (\Exception $e) {
            DB::rollBack();
            Log::error('Error Update: '.$e->getMessage());

            return redirect()->back()->with('error', 'Ocurrió un error al actualizar.');
        }

    }

    public function delete(Request $request, $id)
    {
        try {
            $request->validate([
                'nombre' => 'required|string|max:255',
                'rfc' => 'required|string|max:13',
                'curp' => 'required|string|max:18',
                'fecha_nacimiento' => 'nullable|date',
                'pais' => 'nullable|string|max:255',
                'archivo' => 'required|file|mimes:pdf',
                'observaciones' => 'nullable|string',
                'acuerdo' => 'nullable|string',
            ]);

            DB::beginTransaction();

            $lista = TbListasNegraCNSF::findOrFail($id);

            // 1) Guardar oficio primero (si mandan archivo)
            if ($request->hasFile('archivo')) {
                $okOficio = $this->oficiosCNSF($request, $id, 2); // 2 = delete

                if (! $okOficio) {
                    DB::rollBack();

                    return redirect()->back()->with('error', 'No se pudo guardar el oficio.');
                }
            }

            $okBitacora = $this->guardarBitacora($id, 2);

            if (! $okBitacora) {
                DB::rollBack();

                return redirect()->back()->with('error', 'No se pudo guardar la bitácora.');
            }

            // 3) Eliminar
            $lista->delete();

            DB::commit();

            return redirect()->back()->with('success', 'Registro eliminado correctamente.');

        } catch (\Exception $e) {
            DB::rollBack();

            // Log detailed exception info
            Log::error('Error Delete: '.$e->getMessage(), [
                'exception' => $e,
                'trace' => $e->getTraceAsString(),
                'file' => $e->getFile(),
                'line' => $e->getLine(),
                'request' => $request->all(),
                'record_id' => $id,
            ]);

            return redirect()->back()->with('error', 'Ocurrió un error al eliminar: '.$e->getMessage());
        }
    }

    /* Guarda bitácora del registro */
    public function guardarBitacora($id, $accion)
    {
        $user = Auth::user(); // Obtener el usuario autenticado
        $LN = TbListasNegraCNSF::where('IDRegistroListaCNSF', $id)->first();

        if (! $LN) {
            return false;
        }

        $insert = LogListaNegraCNSF::create([
            'IDRegistroListaCNSF' => $LN->IDRegistroListaCNSF,
            'IDAccion' => $accion,
            'Nombre' => $LN->Nombre,
            'Direccion' => $LN->Direccion,
            'RFC' => $LN->RFC,
            'CURP' => $LN->CURP,
            'Pais' => $LN->Pais,
            'FechaNacimiento' => $LN->FechaNacimiento,
            'OficiosRelacionados' => $LN->OficiosRelacionados,
            'Observaciones' => $LN->Observaciones,
            'Acuerdo' => $LN->Acuerdo,
            'UsuarioAlta' => $LN->UsuarioAlta,
            'TimeStampAlta' => $LN->TimeStampAlta,
            'UsuarioModif' => $user->usuario ? $user->usuario : 'Sistema',
            'TimeStampModif' => $LN->TimeStampModif,
        ]);

        return $insert ? true : false;
    }

    /* Guarda archivo/oficio en TbControlOficios */
    public function oficiosCNSF(Request $request, $id, $accion)
    {
        $archivo = $request->file('archivo');
        $nombreArchivo = time().'_'.$archivo->getClientOriginalName();

        try {
            // 1. Guardar en storage/app/public/oficios
            $storagePath = storage_path('app/public/oficios');
            if (! file_exists($storagePath)) {
                mkdir($storagePath, 0755, true);
            }

            $archivo->move($storagePath, $nombreArchivo);

            // Verificar que se guardó correctamente
            if (! file_exists($storagePath.'/'.$nombreArchivo)) {
                throw new \Exception('No se pudo guardar el archivo en storage');
            }

            // 2. Guardar también en public/storage/oficios
            $publicPath = public_path('storage/oficios');
            if (! file_exists($publicPath)) {
                mkdir($publicPath, 0755, true);
            }

            // Copiar el archivo a la ubicación pública
            copy($storagePath.'/'.$nombreArchivo, $publicPath.'/'.$nombreArchivo);

            // 3. Guardar en BD
            $registro = TbControlOficios::create([
                'IDListaN' => $id,
                'PathArchivo' => 'oficios/'.$nombreArchivo, // Ruta relativa para storage
                'Archivo' => $nombreArchivo,
                'IDAccion' => $accion,
                'TimeStampArchivo' => now(),
            ]);

            if (! $registro) {
                throw new \Exception('No se pudo guardar el registro en BD');
            }

            return true;

        } catch (\Exception $e) {
            Log::error('Error guardando oficio: '.$e->getMessage());

            return false;
        }
    }

    public function buscar(Request $request)
    {
        try {
            $id = $request->input('IDCliente');

            if (empty($id)) {
                return response()->json([
                    'success' => false,
                    'mensaje' => 'Debe enviar el campo ID.',
                ], 400);
            }

            // 1. Obtener datos del cliente
            $cliente = TbClientes::select(
                'IDCliente',
                'RFC',
                'CURP',
                'Nombre',
                'ApellidoPaterno',
                'ApellidoMaterno',
                'RazonSocial',
                'IDTipoPersona',
                'Activo',
                'EsPPEActivo'
            )
                ->where('IDCliente', $id)
                ->first();

            if (! $cliente) {
                return response()->json([
                    'codigoError' => 1,
                    'error' => 'El cliente no existe.',
                ], 404);
            }

            $rfc = strtoupper(trim((string) $cliente->RFC));

            // El RFC genérico no identifica a una persona: se omite para evitar falsos positivos.
            if ($rfc === 'XAXX010101000') {
                $rfc = '';
            }

            // Determinar tipo de persona (1 = física, 2 = moral) para la búsqueda por nombre.
            $tipoPersona = (int) ($cliente->IDTipoPersona ?? 0);
            if (! in_array($tipoPersona, [1, 2], true)) {
                $tieneRazonSocial = trim((string) $cliente->RazonSocial) !== '';
                $tieneNombre = trim((string) $cliente->Nombre) !== '';
                $tipoPersona = $tieneRazonSocial && ! $tieneNombre ? 2 : 1;
            }

            // 2. Buscar coincidencias en las listas locales (UIF y CNSF)
            $analisis = app(AnalizadorListasNegras::class)->analizar([
                'IDTipoPersona' => $tipoPersona,
                'RFC' => $rfc,
                'CURP' => $cliente->CURP,
                'nombre' => $cliente->Nombre,
                'apellidoPaterno' => $cliente->ApellidoPaterno,
                'apellidoMaterno' => $cliente->ApellidoMaterno,
                'razonSocial' => $cliente->RazonSocial,
            ]);

            $esPPE = (bool) $cliente->EsPPEActivo;

            // 3. Construir el detalle con el formato que consume el SIT
            $nombreCliente = $this->nombreClienteParaBusqueda($cliente, $tipoPersona);

            $detalle = collect($analisis['detalleListaBloqueadas'] ?? [])
                ->map(function (array $item) use ($cliente, $nombreCliente) {
                    $fuente = $item['fuente'] ?? $item['lista'] ?? '';

                    return [
                        'lista' => $fuente === 'CNSF' ? 'Listas Negra CNSF' : 'Listas Negra UIF',
                        'nombreDetectado' => $this->extraerAliasCoincidente(
                            (string) ($item['nombreDetectado'] ?? ''),
                            $nombreCliente
                        ),
                        'IDListaOrigen' => $item['IDListaOrigen'] ?? null,
                        'cargo' => $item['cargo'] ?? '',
                        'PPEActivo' => false,
                        'clienteAutorizado' => (bool) $cliente->Activo,
                    ];
                })
                ->values()
                ->all();

            return response()->json([
                'registrosEncontrados' => count($detalle),
                'esPPE' => $esPPE,
                'personaBloqueada' => ! empty($detalle),
                'detalleListaBloqueadas' => $detalle,
            ], 200);

        } catch (\Exception $e) {
            Log::error('Error al buscar en listas negras: '.$e->getMessage());

            return response()->json([
                'success' => false,
                'mensaje' => 'Error al buscar información: '.$e->getMessage(),
            ], 500);
        }
    }

    /**
     * Nombre con el que se busca al cliente en las listas (física: nombre completo, moral: razón social).
     */
    private function nombreClienteParaBusqueda(TbClientes $cliente, int $tipoPersona): string
    {
        $razonSocial = trim((string) $cliente->RazonSocial);

        if ($tipoPersona === 2) {
            return $razonSocial;
        }

        $nombreCompleto = trim(implode(' ', array_filter([
            $cliente->Nombre,
            $cliente->ApellidoPaterno,
            $cliente->ApellidoMaterno,
        ], fn ($valor) => trim((string) $valor) !== '')));

        return $nombreCompleto !== '' ? $nombreCompleto : $razonSocial;
    }

    /**
     * Los registros de CNSF pueden contener varios alias separados por "|".
     * Se devuelve únicamente el alias que más se parece al nombre del cliente.
     */
    private function extraerAliasCoincidente(string $nombreRegistro, string $nombreCliente): string
    {
        $nombreRegistro = trim($nombreRegistro);

        if ($nombreRegistro === '' || ! str_contains($nombreRegistro, '|')) {
            return $nombreRegistro;
        }

        $nombreCliente = trim($nombreCliente);

        if ($nombreCliente === '') {
            return $nombreRegistro;
        }

        $mejorAlias = $nombreRegistro;
        $mejorPuntaje = -1;

        foreach (explode('|', $nombreRegistro) as $alias) {
            $alias = trim($alias);

            if ($alias === '') {
                continue;
            }

            similar_text(mb_strtoupper($nombreCliente), mb_strtoupper($alias), $porcentaje);

            if ($porcentaje > $mejorPuntaje) {
                $mejorPuntaje = $porcentaje;
                $mejorAlias = $alias;
            }
        }

        return $mejorAlias;
    }
}
