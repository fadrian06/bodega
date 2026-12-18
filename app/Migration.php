<?php
declare(strict_types=1);

namespace App;

use PDO;

interface Migration
{
    public function up(PDO $pdo): void;
}