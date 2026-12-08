<?php

namespace Modules\Security\Models;

use Illuminate\Database\Eloquent\Model;
use Spatie\Activitylog\LogOptions;
use Spatie\Activitylog\Traits\LogsActivity;

/** Regel je Kunde abgeschaltet bzw. mit eigenen Optionen */
class RuleSetting extends Model
{
    use LogsActivity;

    protected $table = 'security_rule_settings';

    protected $fillable = ['customer_id', 'rule', 'enabled', 'options', 'updated_by'];

    protected function casts(): array
    {
        return ['enabled' => 'boolean', 'options' => 'array'];
    }

    public function getActivitylogOptions(): LogOptions
    {
        return LogOptions::defaults()->logOnly(['rule', 'enabled', 'options'])->logOnlyDirty()->dontSubmitEmptyLogs()->useLogName('security');
    }
}
