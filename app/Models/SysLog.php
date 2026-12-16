<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/** Bitácora de auditoría: quién hizo qué, cuándo y desde dónde. */
class SysLog extends Model
{
    public const UPDATED_AT = null;

    protected $fillable = ['empresa_id', 'modulo', 'tabla', 'registro_id', 'registro', 'accion', 'detalle', 'usuario_id', 'ip'];

    protected function casts(): array
    {
        return ['created_at' => 'datetime'];
    }

    public function empresa(): BelongsTo
    {
        return $this->belongsTo(Empresa::class)->withTrashed();
    }

    public function usuario(): BelongsTo
    {
        return $this->belongsTo(User::class, 'usuario_id')->withTrashed();
    }

    public static function registrar(string $modulo, Model $registro, string $accion, ?string $detalle = null, ?int $usuarioId = null): self
    {
        $usuarioId ??= auth()->id();
        // Empresa en la que ocurrió: la del registro afectado, la empresa misma o la de trabajo de quien lo hizo
        $empresa = $registro instanceof Empresa ? $registro->getKey()
            : ($registro->getAttribute('empresa_id') ?? ($usuarioId ? (auth()->id() === $usuarioId ? auth()->user()?->empresa_activa_id : User::whereKey($usuarioId)->value('empresa_activa_id')) : null));

        return self::create([
            'empresa_id' => $empresa,
            'modulo' => $modulo,
            'tabla' => $registro->getTable(),
            'registro_id' => $registro->getKey(),
            'registro' => $registro->email ?? $registro->rfc ?? $registro->name ?? null,
            'accion' => $accion,
            'detalle' => $detalle,
            'usuario_id' => $usuarioId,
            'ip' => request()?->ip(),
        ]);
    }
}
