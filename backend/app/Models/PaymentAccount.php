<?php
namespace App\Models;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Builder;
class PaymentAccount extends Model {
    protected $fillable = ['method','name_en','name_bn','account_number','account_name','instructions_en','instructions_bn','is_active','sort_order','bank_name','branch_name','routing_number'];
    protected function casts(): array { return ['is_active'=>'boolean','sort_order'=>'integer']; }
    public function scopeActive(Builder $q): Builder { return $q->where('is_active', true)->orderBy('sort_order'); }
}
