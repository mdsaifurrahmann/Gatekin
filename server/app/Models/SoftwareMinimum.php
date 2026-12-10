<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Model;

/**
 * The lowest version of an app IT accepts; installs below it are flagged.
 *
 * @property int $id
 * @property string $name
 * @property string $min_version
 * @property int|null $created_by
 */
#[Fillable(['name', 'min_version', 'created_by'])]
class SoftwareMinimum extends Model {}
