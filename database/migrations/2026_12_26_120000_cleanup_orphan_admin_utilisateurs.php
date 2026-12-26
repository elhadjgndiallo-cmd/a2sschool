<?php

use App\Models\Utilisateur;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Supprime les utilisateurs admin orphelins (email encore présent
     * alors que le compte n'est plus dans personnel_administration).
     */
    public function up(): void
    {
        if (!Schema::hasTable('utilisateurs') || !Schema::hasTable('personnel_administration')) {
            return;
        }

        $query = DB::table('utilisateurs as u')
            ->leftJoin('personnel_administration as p', 'p.utilisateur_id', '=', 'u.id')
            ->whereIn('u.role', ['admin', 'personnel_admin'])
            ->whereNull('p.id')
            ->select('u.id');

        if (Schema::hasTable('eleves')) {
            $query->whereNotExists(function ($q) {
                $q->select(DB::raw(1))->from('eleves')->whereColumn('eleves.utilisateur_id', 'u.id');
            });
        }

        if (Schema::hasTable('enseignants')) {
            $query->whereNotExists(function ($q) {
                $q->select(DB::raw(1))->from('enseignants')->whereColumn('enseignants.utilisateur_id', 'u.id');
            });
        }

        if (Schema::hasTable('parents')) {
            $query->whereNotExists(function ($q) {
                $q->select(DB::raw(1))->from('parents')->whereColumn('parents.utilisateur_id', 'u.id');
            });
        }

        $ids = $query->pluck('id');

        foreach ($ids as $id) {
            $utilisateur = Utilisateur::find($id);
            if ($utilisateur && !$utilisateur->isSuperAdmin()) {
                $utilisateur->supprimerDefinitivementCompteAdmin();
            }
        }
    }

    public function down(): void
    {
        // Nettoyage irréversible des comptes orphelins.
    }
};
