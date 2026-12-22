<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

/** لا يُمرَّر مدخل الطلب مباشرة إلى النماذج؛ المتحكمات تبني الحقول المسموحة صراحة. */
abstract class Base extends Model
{
    protected $guarded = ['id'];
}
