<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class AuditLog extends Model
{
    protected $fillable = [
        'user_id',
        'action',
        'module',
        'record_id',
        'old_values',
        'new_values',
        'ip_address',
    ];

    protected $casts = [
        'old_values' => 'array',
        'new_values' => 'array',
    ];

    protected $appends = ['description'];

    public function getDescriptionAttribute(): string
    {
        $action = $this->action ?? 'Aksi';
        $module = $this->module ?? 'Sistem';
        $ref = $this->record_id ? " (#{$this->record_id})" : '';

        $detail = '';
        if (is_array($this->new_values) && !empty($this->new_values)) {
            $summary = [];
            foreach (array_slice($this->new_values, 0, 3, true) as $k => $v) {
                if (is_scalar($v)) {
                    $summary[] = "{$k}: {$v}";
                }
            }
            if (!empty($summary)) {
                $detail = ' - ' . implode(', ', $summary);
            }
        }

        return "{$action} pada {$module}{$ref}{$detail}";
    }

    public function user()
    {
        return $this->belongsTo(User::class);
    }

    public static function log(string $action, string $module, ?int $recordId = null, ?array $old = null, ?array $new = null)
    {
        return self::create([
            'user_id' => auth()->id(),
            'action' => $action,
            'module' => $module,
            'record_id' => $recordId,
            'old_values' => $old,
            'new_values' => $new,
            'ip_address' => request()->ip(),
        ]);
    }
}
