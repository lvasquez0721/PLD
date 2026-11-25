<?php

namespace App\Services\Sit;

use App\Models\Clientes\CatIDClientesSistema;
use App\Models\Sit\SitReferenciaExterna;

class ReferenciaExternaService
{
    public function buscar(string $entidad, string $idExterno): ?int
    {
        $id = SitReferenciaExterna::query()
            ->where('entidad', $entidad)
            ->where('id_externo', $idExterno)
            ->value('id_local');

        return $id === null ? null : (int) $id;
    }

    public function registrar(string $entidad, string $idExterno, int $idLocal, ?string $hashPayload = null, ?int $loteId = null): SitReferenciaExterna
    {
        return SitReferenciaExterna::updateOrCreate(
            [
                'entidad' => $entidad,
                'id_externo' => $idExterno,
            ],
            [
                'id_local' => $idLocal,
                'hash_payload' => $hashPayload,
                'ultimo_lote_id' => $loteId,
            ]
        );
    }

    /**
     * Busca el cliente PLD asociado a un identificador externo de SIT.
     *
     * @return array{ids:array<int,int>,ambiguo:bool}
     */
    public function clientesPorIdExterno(int $idsistema, string $idExterno): array
    {
        $ids = CatIDClientesSistema::query()
            ->where('IDSistema', $idsistema)
            ->where('NCliente', $idExterno)
            ->pluck('IDCliente')
            ->map(fn ($id) => (int) $id)
            ->unique()
            ->values()
            ->all();

        return [
            'ids' => $ids,
            'ambiguo' => count($ids) > 1,
        ];
    }

    /**
     * Hash determinista de un registro para detectar cambios en reenvíos.
     */
    public function hashRegistro(array $registro): string
    {
        return hash('sha256', json_encode($this->canonicalizar($registro), JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES));
    }

    public function hashPayload(array $payload): string
    {
        return hash('sha256', json_encode($this->canonicalizar($payload), JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES));
    }

    private function canonicalizar($valor)
    {
        if (! is_array($valor)) {
            return $valor;
        }

        if (array_is_list($valor)) {
            return array_map(fn ($item) => $this->canonicalizar($item), $valor);
        }

        ksort($valor);

        return array_map(fn ($item) => $this->canonicalizar($item), $valor);
    }
}
