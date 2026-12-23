<?php

namespace App\Models\Finances;

use App\Models\Model;
use Illuminate\Database\Eloquent\Concerns\HasUlids;
use Illuminate\Database\Eloquent\SoftDeletes;

class PaymentTermTemplateItem extends Model {
    use HasUlids, SoftDeletes;

    public static $parentRelation = 'paymentTermTemplate';
    protected $guarded            = ['id'];
    protected $casts              = ['invoice_portion' => 'float', 'discount' => 'float'];
    public string $translateKey   = 'finances.paymentTerm';

    public static function templateLink() {
        return ':invoice_portion% / :credit_period hari';
    }

    protected array $configColumns = [
        'due_date_based_on' => [
            'linkable'   => true,
            'order'      => 1,
            'show'       => true,
            'valueTrans' => 'finances.paymentTerm.columns.due_date_based_on.options',
        ],
        'credit_period' => [
            'linkable' => true,
            'type'     => 'numeric',
            'order'    => 2,
            'show'     => true,
        ],
        'invoice_portion' => [
            'linkable' => true,
            'type'     => 'numeric',
            'order'    => 3,
            'show'     => true,
        ],
        'discount_type'     => ['linkable' => true],
        'discount'          => ['type' => 'numeric', 'linkable' => true],
        'payment_method_id' => ['linkable' => true],
        'paymentMethod'     => [
            'order' => 4,
            'show'  => true,
        ],
    ];

    public function paymentTermTemplate() {
        return $this->belongsTo(PaymentTermTemplate::class, 'payment_term_template_id');
    }

    public function paymentMethod() {
        return $this->belongsTo(PaymentMethod::class);
    }
}
