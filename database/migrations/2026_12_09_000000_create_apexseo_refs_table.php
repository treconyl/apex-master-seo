<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

// Posts the app created, keyed by the app's client_ref: a retried create returns the same post, and only these may be published.
return new class extends Migration
{
    /** The post model's connection (the migrator runs up/down on it), so a post and its ref commit in one transaction. */
    public function getConnection()
    {
        $class = config('apexseo.post_model');
        class_exists($class) || throw new RuntimeException("apexseo.post_model ($class) not found: publish config/apexseo.php and set it before migrating");

        return (new $class)->getConnectionName();
    }

    public function up(): void
    {
        Schema::create('apexseo_refs', function (Blueprint $t) {
            $t->id();
            $t->string('client_ref', 100)->unique();
            $t->string('post_key', 100)->index();
            $t->timestamps();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('apexseo_refs');
    }
};
