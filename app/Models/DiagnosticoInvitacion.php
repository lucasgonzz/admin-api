<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Carbon;

/**
 * Una invitación por mail a la reunión de un diagnóstico (misión invitacion-reunion-diagnostico, 21/12/2026). La crea y la mueve de estado
 * `App\Services\Diagnostico\DiagnosticoInvitacionService`: `enviando` → `enviada` o `fallida`.
 */
class DiagnosticoInvitacion extends Model
{
    /** Se está creando la sala y mandando el mail. */
    const ESTADO_ENVIANDO = 'enviando';

    /** El servidor de correo aceptó el mail (no confirma que el lead lo haya abierto). */
    const ESTADO_ENVIADA = 'enviada';

    /** Algo falló: el motivo queda en `error`. */
    const ESTADO_FALLIDA = 'fallida';

    /** La sala se creó en Google Calendar al enviar. */
    const SALA_GOOGLE = 'google';

    /** El link lo pegó Lucas. */
    const SALA_PEGADA = 'pegada';

    /** La reunión ya tenía link guardado. */
    const SALA_EXISTENTE = 'existente';

    /** Minutos a partir de los cuales una fila `enviando` se da por cortada. */
    const MINUTOS_DE_CORTE = 2;

    /** Lo que se le informa a Lucas de una fila que quedó colgada. */
    const ERROR_CORTADA = 'Se cortó antes de terminar: no sabemos si el mail salió.';

    /** @var string */
    protected $table = 'diagnostico_invitaciones';

    /** @var array<int, string> Todo es escritura del servidor. */
    protected $guarded = [];

    /** @var array<string, string> */
    protected $casts = [
        'lead_cuestionario_id' => 'integer',
        'lead_id'              => 'integer',
        'duracion_minutos'     => 'integer',
        'calendar_admin_id'    => 'integer',
        'admin_id'             => 'integer',
        'reunion_inicio'       => 'datetime',
        'enviada_at'           => 'datetime',
    ];

    /**
     * Sin relaciones que precargar por defecto.
     *
     * @param \Illuminate\Database\Eloquent\Builder $query Consulta.
     *
     * @return void
     */
    public function scopeWithAll($query)
    {
    }

    /**
     * El diagnóstico invitado.
     *
     * @return \Illuminate\Database\Eloquent\Relations\BelongsTo
     */
    public function cuestionario()
    {
        return $this->belongsTo(LeadCuestionario::class, 'lead_cuestionario_id');
    }

    /**
     * ¿Quedó `enviando` hace más de {@see MINUTOS_DE_CORTE} minutos (el proceso se cortó)?
     *
     * @return bool
     */
    public function quedo_cortada(): bool
    {
        return $this->estado === self::ESTADO_ENVIANDO
            && $this->created_at !== null
            && $this->created_at->lt(Carbon::now()->subMinutes(self::MINUTOS_DE_CORTE));
    }

    /**
     * La fila como la lee la SPA. Una `enviando` cortada se PRESENTA como `fallida`, sin escribirla.
     *
     * @return array<string, mixed> `{id, estado, email, inicio, duracion_minutos, enviada_at, error}`.
     */
    public function presentar(): array
    {
        $cortada = $this->quedo_cortada();

        return [
            'id'               => (int) $this->id,
            'estado'           => $cortada ? self::ESTADO_FALLIDA : (string) $this->estado,
            'email'            => (string) $this->email,
            /* `reunion_inicio` ya está en hora de Argentina: se muestra tal cual. */
            'inicio'           => $this->reunion_inicio !== null ? $this->reunion_inicio->format('Y-m-d H:i') : null,
            'duracion_minutos' => (int) $this->duracion_minutos,
            'enviada_at'       => $this->enviada_at !== null
                ? $this->enviada_at->copy()->setTimezone('America/Argentina/Buenos_Aires')->toIso8601String()
                : null,
            'error'            => $cortada ? self::ERROR_CORTADA : $this->error,
        ];
    }
}
