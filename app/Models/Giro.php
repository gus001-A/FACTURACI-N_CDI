<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\SoftDeletes;

/** Giro del negocio: serie y consecutivo propios para notas de venta, con su logotipo y formato impreso. */
class Giro extends Model
{
    use SoftDeletes;

    protected $fillable = ['empresa_id', 'nombre', 'serie', 'folio_siguiente', 'digitos', 'logo', 'color', 'nombre_comercial', 'telefono', 'correo', 'domicilio', 'leyenda', 'orden', 'created_by', 'updated_by'];

    protected function casts(): array
    {
        return ['folio_siguiente' => 'integer', 'digitos' => 'integer', 'orden' => 'integer'];
    }

    public function empresa(): BelongsTo
    {
        return $this->belongsTo(Empresa::class)->withTrashed();
    }

    public function folio(int $n): string
    {
        return $this->serie.'-'.str_pad((string) $n, $this->digitos, '0', STR_PAD_LEFT);
    }

    public function siguiente(): string
    {
        return $this->folio($this->folio_siguiente);
    }

    public function ultimo(): ?string
    {
        return $this->folio_siguiente > 1 ? $this->folio($this->folio_siguiente - 1) : null;
    }

    /** Logotipo que se imprime: el del giro o, si no tiene, el general de la empresa. */
    public function logoEfectivo(): ?string
    {
        return $this->logo ?: $this->empresa?->logo;
    }

    /**
     * Datos con los que se imprime una nota de este giro. Al emitir una nota se guarda esta foto
     * para que conserve los datos y el logotipo originales aunque después cambie la configuración.
     */
    public function datosFormato(): array
    {
        $e = $this->empresa;

        return [
            'giro' => $this->nombre,
            'color' => $this->color,
            'logo' => $this->logoEfectivo(),
            'nombre_comercial' => $this->nombre_comercial ?: $e->nombre_corto,
            'telefono' => $this->telefono ?: $e->telefono,
            'correo' => $this->correo ?: $e->correo,
            'domicilio' => $this->domicilio ?: $e->domicilioTexto(),
            'leyenda' => $this->leyenda,
            'razon_social' => $e->razon_social,
            'rfc' => $e->rfc,
            'regimen' => $e->regimen_fiscal,
        ];
    }
}
