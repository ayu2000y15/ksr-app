<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;

class ShiftChangeLog extends Model
{
    use HasFactory;

    protected $fillable = [
        'causer_id',
        'user_id',
        'shift_date',
        'from_state',
        'to_state',
        'source',
        'memo',
        'memo_updated_by',
        'memo_updated_at',
    ];

    protected $casts = [
        'shift_date' => 'date',
        'memo_updated_at' => 'datetime',
    ];

    // 変更した人
    public function causer()
    {
        return $this->belongsTo(User::class, 'causer_id');
    }

    // 変更された対象ユーザー
    public function user()
    {
        return $this->belongsTo(User::class, 'user_id');
    }

    // メモを最後に更新した人
    public function memoUpdatedBy()
    {
        return $this->belongsTo(User::class, 'memo_updated_by');
    }
}
