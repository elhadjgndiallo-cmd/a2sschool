<?php

namespace App\Models;

use Illuminate\Contracts\Auth\MustVerifyEmail;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Foundation\Auth\User as Authenticatable;
use Illuminate\Notifications\Notifiable;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Facades\Storage;

class Utilisateur extends Authenticatable
{
    use HasFactory, Notifiable;

    /**
     * Le nom de la table associée au modèle.
     *
     * @var string
     */
    protected $table = 'utilisateurs'; // On s'assure que le nom de la table est correct

    /**
     * Les attributs qui sont assignables en masse.
     *
     * @var array<int, string>
     */
    protected $fillable = [
        'name',
        'nom',
        'prenom', 
        'email',
        'password',
        'telephone',
        'adresse',
        'sexe',
        'date_naissance',
        'lieu_naissance',
        'photo_profil',
        'role', // admin, teacher, student, parent
        'actif',
    ];

    /**
     * Les attributs qui doivent être cachés pour la sérialisation.
     *
     * @var array<int, string>
     */
    protected $hidden = [
        'password',
        'remember_token',
    ];

    /**
     * Les attributs qui doivent être castés.
     *
     * @var array<string, string>
     */
    protected $casts = [
        'email_verified_at' => 'datetime',
        'password' => 'hashed',
        'date_naissance' => 'date',
        'actif' => 'boolean'
    ];

    /**
     * Accesseur pour récupérer le nom à partir du champ name ou nom
     */
    public function getNomAttribute($value)
    {
        // Si le champ nom est vide mais name existe, extraire le nom du champ name
        if (empty($value) && !empty($this->attributes['name'])) {
            $nameParts = explode(' ', $this->attributes['name']);
            // Le nom est généralement le dernier élément
            return end($nameParts);
        }
        return $value;
    }

    /**
     * Accesseur pour récupérer le prénom à partir du champ name ou prenom
     */
    public function getPrenomAttribute($value)
    {
        // Si le champ prenom est vide mais name existe, extraire le prénom du champ name
        if (empty($value) && !empty($this->attributes['name'])) {
            $nameParts = explode(' ', $this->attributes['name']);
            // Le prénom est généralement le premier élément (ou tous sauf le dernier)
            array_pop($nameParts); // Enlever le dernier élément (nom)
            return implode(' ', $nameParts);
        }
        return $value;
    }

    /**
     * Mutateur pour mettre à jour le champ name quand nom ou prenom change
     */
    public function setNomAttribute($value)
    {
        $this->attributes['nom'] = $value;
        $this->updateNameField();
    }

    /**
     * Mutateur pour mettre à jour le champ name quand nom ou prenom change
     */
    public function setPrenomAttribute($value)
    {
        $this->attributes['prenom'] = $value;
        $this->updateNameField();
    }

    /**
     * Mettre à jour le champ name basé sur nom et prenom
     */
    protected function updateNameField()
    {
        $prenom = $this->attributes['prenom'] ?? '';
        $nom = $this->attributes['nom'] ?? '';
        
        if (!empty($prenom) || !empty($nom)) {
            $this->attributes['name'] = trim($prenom . ' ' . $nom);
        }
    }

    /**
     * Relation avec le profil élève (inscription de l'année scolaire active).
     */
    public function eleve()
    {
        $anneeId = \App\Models\AnneeScolaire::anneeActive()?->id;

        $relation = $this->hasOne(Eleve::class);

        if ($anneeId) {
            return $relation->where('annee_scolaire_id', $anneeId);
        }

        return $relation->latestOfMany();
    }

    /**
     * Toutes les inscriptions élève (toutes années).
     */
    public function eleves()
    {
        return $this->hasMany(Eleve::class);
    }

    /**
     * Relation avec le profil enseignant (année scolaire active).
     */
    public function enseignant()
    {
        $anneeId = \App\Models\AnneeScolaire::anneeActive()?->id;

        $relation = $this->hasOne(Enseignant::class);

        if ($anneeId) {
            return $relation->where('annee_scolaire_id', $anneeId);
        }

        return $relation->latestOfMany();
    }

    /**
     * Tous les profils enseignant (toutes années).
     */
    public function enseignants()
    {
        return $this->hasMany(Enseignant::class);
    }

    /**
     * Relation avec le profil parent
     */
    public function parent()
    {
        return $this->hasOne(ParentModel::class);
    }

    /**
     * Relation avec le profil personnel d'administration
     */
    public function personnelAdministration()
    {
        return $this->hasOne(PersonnelAdministration::class);
    }

    /**
     * Relation avec les absences saisies
     */
    public function absencesSaisies()
    {
        return $this->hasMany(Absence::class, 'saisi_par');
    }

    /**
     * Relation avec les paiements encaissés
     */
    public function paiementsEncaisses()
    {
        return $this->hasMany(Paiement::class, 'encaisse_par');
    }

    /**
     * Scope pour les utilisateurs actifs
     */
    public function scopeActif($query)
    {
        return $query->where('actif', true);
    }

    /**
     * Scope pour filtrer par rôle
     */
    public function scopeRole($query, $role)
    {
        return $query->where('role', $role);
    }

    /**
     * Exclure le super-admin (compte système caché) des listes.
     */
    public function scopeMasquerSysteme($query)
    {
        return $query->where('role', '!=', 'super_admin');
    }

    /**
     * Cycle géré par ce compte (personnel limité), sinon null.
     */
    public function cycleGere(): ?string
    {
        if ($this->isAdmin() || $this->isSuperAdmin()) {
            return null;
        }

        if ($this->role !== 'personnel_admin') {
            return null;
        }

        return $this->personnelAdministration?->cycle;
    }

    public function estLimiteParCycle(): bool
    {
        return $this->cycleGere() !== null;
    }

    public function peutGererClasse(?Classe $classe): bool
    {
        $cycle = $this->cycleGere();
        if (!$cycle) {
            return true;
        }

        return $classe && $classe->cycle() === $cycle;
    }

    public function abortSiHorsCycle(?Classe $classe): void
    {
        if (!$this->peutGererClasse($classe)) {
            abort(403, 'Cette classe n\'appartient pas à votre cycle.');
        }
    }

    /**
     * Vérifier si l'utilisateur a un rôle spécifique
     */
    public function hasRole($role)
    {
        if ($role === 'admin' && $this->isSuperAdmin()) {
            return true;
        }

        if ($role === 'teacher') {
            return $this->isTeacher();
        }

        if ($role === 'personnel_admin') {
            return $this->role === 'personnel_admin' || $this->aProfilPersonnelAdmin();
        }

        return $this->role === $role;
    }

    public function aProfilEnseignant(): bool
    {
        return $this->enseignants()->exists();
    }

    public function aProfilPersonnelAdmin(): bool
    {
        return $this->personnelAdministration()->exists();
    }

    /**
     * Un enseignant peut recevoir un profil admin sans nouveau compte.
     */
    public function peutRecevoirProfilPersonnelAdmin(): bool
    {
        if ($this->isSuperAdmin() || $this->aProfilPersonnelAdmin()) {
            return false;
        }

        if ($this->eleve()->exists() || $this->parent()->exists()) {
            return false;
        }

        return $this->role === 'teacher' || $this->aProfilEnseignant();
    }

    /**
     * Fusionne un compte enseignant déjà créé dans ce compte admin.
     * L’e-mail et le mot de passe conservés sont ceux de l’administrateur.
     */
    public function fusionnerProfilEnseignantDepuis(self $source): void
    {
        if ((int) $source->id === (int) $this->id) {
            throw new \RuntimeException('Impossible de fusionner un compte avec lui-même.');
        }

        if ($source->isSuperAdmin() || $this->isSuperAdmin()) {
            throw new \RuntimeException('Le compte système ne peut pas être fusionné.');
        }

        if ($source->aProfilPersonnelAdmin() || $source->isAdmin()) {
            throw new \RuntimeException('Le compte choisi est aussi administrateur. Fusion impossible.');
        }

        if (!$source->aProfilEnseignant()) {
            throw new \RuntimeException('Ce compte n’a pas de profil enseignant.');
        }

        if ($source->eleve()->exists() || $source->parent()->exists()) {
            throw new \RuntimeException('Ce compte enseignant est lié à un élève ou un parent.');
        }

        foreach ($source->enseignants()->get() as $ens) {
            $deja = $this->enseignants()
                ->where('annee_scolaire_id', $ens->annee_scolaire_id)
                ->exists();
            if ($deja) {
                throw new \RuntimeException('Ce compte admin a déjà un profil enseignant pour la même année scolaire.');
            }
        }

        foreach ($source->enseignants()->get() as $ens) {
            $ens->utilisateur_id = $this->id;
            $ens->save();
        }

        if (!$this->photo_profil && $source->photo_profil) {
            $this->photo_profil = $source->photo_profil;
            $this->save();
            $source->photo_profil = null;
            $source->save();
        }

        $source->detacherReferencesAvantSuppression((int) $this->id);
        $source->forcerSuppressionLigneUtilisateur((int) $source->id);
    }

    /**
     * Un admin peut recevoir un profil enseignant sans nouveau compte.
     */
    public function peutRecevoirProfilEnseignant(): bool
    {
        if ($this->isSuperAdmin()) {
            return false;
        }

        if ($this->eleve()->exists() || $this->parent()->exists()) {
            return false;
        }

        if (!in_array($this->role, ['admin', 'personnel_admin'], true) && !$this->aProfilPersonnelAdmin()) {
            return false;
        }

        $anneeId = \App\Models\AnneeScolaire::anneeActive()?->id;
        if ($anneeId && $this->enseignants()->where('annee_scolaire_id', $anneeId)->exists()) {
            return false;
        }

        return true;
    }

    /**
     * Vérifier si l'utilisateur est un admin (visible)
     */
    public function isAdmin()
    {
        return $this->role === 'admin';
    }

    /**
     * Super-admin caché : invisible dans les listes, peut gérer l'admin visible.
     */
    public function isSuperAdmin(): bool
    {
        return $this->role === 'super_admin';
    }

    /**
     * Administrateur principal (visible) : tous les droits sauf le compte système.
     */
    public function isPrincipalAdmin(): bool
    {
        return $this->role === 'admin';
    }

    /**
     * Seul l'administrateur système peut créer un administrateur principal.
     */
    public function canCreatePrincipalAdmin(): bool
    {
        return $this->isSuperAdmin();
    }

    /**
     * Interdire la création d'un administrateur principal hors compte système.
     */
    public static function abortUnlessCanCreatePrincipalAdmin(): void
    {
        $acteur = auth()->user();
        if (!$acteur || !$acteur->canCreatePrincipalAdmin()) {
            abort(403, 'Seul l\'administrateur système peut créer un compte administrateur principal.');
        }
    }

    /**
     * Ancien nom : le compte caché est désormais super_admin.
     */
    public function isSystemAdmin(): bool
    {
        return $this->isSuperAdmin();
    }

    /**
     * Interdire l'accès au super-admin, et à l'admin visible sauf pour le super-admin.
     */
    public static function abortIfSystemAdmin(?self $utilisateur): void
    {
        if (!$utilisateur) {
            return;
        }

        if ($utilisateur->isSuperAdmin()) {
            abort(403, 'Ce compte administrateur système n\'est pas accessible.');
        }

        $acteur = auth()->user();
        if ($utilisateur->isAdmin() && (!$acteur || !$acteur->isSuperAdmin())) {
            abort(403, 'Seul le compte administrateur système peut gérer cet administrateur.');
        }
    }

    /**
     * Vérifier si l'utilisateur est un enseignant
     */
    public function isTeacher()
    {
        return $this->role === 'teacher' || $this->aProfilEnseignant();
    }

    /**
     * Vérifier si l'utilisateur est un élève
     */
    public function isStudent()
    {
        return $this->hasRole('student');
    }

    /**
     * Vérifier si l'utilisateur est un parent
     */
    public function isParent()
    {
        return $this->hasRole('parent');
    }

    /**
     * Vérifier si l'utilisateur est un personnel d'administration
     */
    public function isPersonnelAdmin()
    {
        return $this->role === 'personnel_admin' || $this->aProfilPersonnelAdmin();
    }

    /**
     * Permission cochée sur le profil admin (pas les droits hérités enseignant).
     */
    public function aPermissionAdmin(string $permission): bool
    {
        if ($this->role === 'admin' || $this->role === 'super_admin') {
            return true;
        }

        if ($this->personnelAdministration) {
            return (bool) $this->personnelAdministration->hasPermission($permission);
        }

        return false;
    }

    /**
     * Admin sans droit « saisir notes » mais enseignant : uniquement ses matières.
     */
    public function saisitNotesCommeEnseignant(): bool
    {
        return $this->isTeacher() && !$this->aPermissionAdmin('notes.create');
    }

    /**
     * Admin sans droit de voir toutes les notes, mais enseignant : ses classes seulement.
     */
    public function voitNotesCommeEnseignant(): bool
    {
        return $this->isTeacher() && !$this->aPermissionAdmin('notes.view');
    }

    /**
     * Vérifier si l'utilisateur a une permission spécifique
     */
    public function hasPermission($permission)
    {
        // Les administrateurs ont toutes les permissions
        if ($this->role === 'admin' || $this->role === 'super_admin') {
            return true;
        }
        
        // Vérifier les permissions pour le personnel d'administration
        if (($this->role === 'personnel_admin' || $this->aProfilPersonnelAdmin()) && $this->personnelAdministration) {
            if ($this->personnelAdministration->hasPermission($permission)) {
                return true;
            }
            if ($this->aProfilEnseignant()) {
                return $this->hasTeacherPermission($permission);
            }

            return false;
        }
        
        // Permissions pour les enseignants
        if ($this->isTeacher()) {
            return $this->hasTeacherPermission($permission);
        }
        
        // Permissions basées sur les rôles pour les événements
        if (str_starts_with($permission, 'evenements.')) {
            return $this->hasEvenementPermission($permission);
        }
        
        return false;
    }

    /**
     * Vérifier les permissions spécifiques aux enseignants
     */
    private function hasTeacherPermission($permission)
    {
        // Permissions de base pour les enseignants
        $teacherPermissions = [
            'notes.view',
            'notes.create',
            'notes.edit',
            'eleves.view',
            'absences.view',
            'absences.create',
            'absences.edit',
            'emplois-temps.view',
            'emplois-temps.create',
            'emplois-temps.edit'
        ];
        
        return in_array($permission, $teacherPermissions);
    }

    /**
     * Vérifier les permissions spécifiques aux événements
     */
    private function hasEvenementPermission($permission)
    {
        switch ($this->role) {
            case 'super_admin':
            case 'admin':
            case 'personnel_admin':
                // Toutes les permissions pour les admins et personnel admin
                return true;
                
            case 'teacher':
                // Les enseignants peuvent voir et créer des événements
                return in_array($permission, ['evenements.view', 'evenements.create']);
                
            case 'parent':
            case 'student':
                // Les parents et élèves peuvent seulement voir les événements
                return $permission === 'evenements.view';
                
            default:
                return false;
        }
    }

    /**
     * Vérifier si l'utilisateur peut accéder aux fonctionnalités d'administration
     */
    public function canAccessAdmin()
    {
        return $this->isSuperAdmin() || $this->isAdmin() || $this->isPersonnelAdmin();
    }

    /**
     * Créer ou réparer le super-admin caché avec les identifiants canoniques.
     */
    public static function ensureHiddenSuperAdmin(
        string $email = 'systeme@a2schoolgn.com',
        string $password = 'Diallo224'
    ): self {
        $parRole = static::where('role', 'super_admin')->first();
        $parEmail = static::where('email', $email)->first();

        if ($parRole && $parEmail && (int) $parRole->id !== (int) $parEmail->id) {
            $parEmail->email = 'ancien-' . $parEmail->id . '-' . $email;
            $parEmail->save();
            $parEmail = null;
        }

        $user = $parRole ?? $parEmail;

        if ($user) {
            $user->fill([
                'email' => $email,
                'password' => $password,
                'role' => 'super_admin',
                'actif' => true,
                'nom' => $user->nom ?: 'Système',
                'prenom' => $user->prenom ?: 'Administrateur',
                'name' => $user->name ?: 'Administrateur Système',
            ]);
            $user->email_verified_at = $user->email_verified_at ?? now();
            $user->save();

            return $user;
        }

        return static::create([
            'nom' => 'Système',
            'prenom' => 'Administrateur',
            'name' => 'Administrateur Système',
            'email' => $email,
            'password' => $password,
            'role' => 'super_admin',
            'email_verified_at' => now(),
            'actif' => true,
        ]);
    }

    /**
     * Accesseur pour le nom complet
     */
    public function getNomCompletAttribute()
    {
        return trim($this->prenom . ' ' . $this->nom);
    }

    /**
     * Si un ancien compte admin (supprimé de la liste, création ratée, désactivé)
     * occupe encore cet email, le retirer pour permettre de recréer le même Gmail.
     * Ne touche pas aux élèves, enseignants, parents, ni au compte système.
     */
    public static function libererEmailSiCompteAdminRecyclable(?string $email): bool
    {
        $email = trim((string) $email);
        if ($email === '') {
            return false;
        }

        $utilisateur = static::where('email', $email)->first();
        if (!$utilisateur) {
            return false;
        }

        if ($utilisateur->isSuperAdmin()) {
            return false;
        }

        if (auth()->id() && (int) auth()->id() === (int) $utilisateur->id) {
            return false;
        }

        if ($utilisateur->eleve()->exists() || $utilisateur->enseignant()->exists() || $utilisateur->parent()->exists()) {
            return false;
        }

        if (!in_array($utilisateur->role, ['admin', 'personnel_admin'], true)) {
            return false;
        }

        $personnel = $utilisateur->personnelAdministration;
        if ($personnel && $personnel->statut === 'actif' && $utilisateur->actif) {
            return false;
        }

        $utilisateur->supprimerDefinitivementCompteAdmin();

        return true;
    }

    /**
     * Suppression définitive d'un compte admin + profil personnel + photos + email.
     * Si la personne enseigne encore, on ne touche pas à l'utilisateur ni à l'email.
     */
    public function supprimerDefinitivementCompteAdmin(): void
    {
        $utilisateurId = (int) $this->id;
        $email = $this->email;
        $gardeCompte = $this->aProfilEnseignant();

        $personnel = $this->personnelAdministration;
        if ($personnel) {
            if (method_exists($personnel, 'cartesPersonnelAdministration')) {
                $personnel->cartesPersonnelAdministration()->delete();
            }
            $personnel->delete();
        }

        PersonnelAdministration::where('utilisateur_id', $utilisateurId)->delete();

        if ($gardeCompte) {
            $this->role = 'teacher';
            $this->save();
            return;
        }

        $this->detacherReferencesAvantSuppression();

        if ($this->photo_profil) {
            Storage::disk('public')->delete($this->photo_profil);
        }

        if ($email && Schema::hasTable('password_reset_tokens') && Schema::hasColumn('password_reset_tokens', 'email')) {
            DB::table('password_reset_tokens')->where('email', $email)->delete();
        }

        $this->forcerSuppressionLigneUtilisateur($utilisateurId);
    }

    /**
     * Garantit que la ligne utilisateurs (donc l'email) disparaît.
     */
    protected function forcerSuppressionLigneUtilisateur(int $utilisateurId): void
    {
        try {
            DB::table('utilisateurs')->where('id', $utilisateurId)->delete();
        } catch (\Throwable $e) {
            $this->detacherClesEtrangeresRestantes($utilisateurId);
            try {
                DB::table('utilisateurs')->where('id', $utilisateurId)->delete();
            } catch (\Throwable $e2) {
                DB::statement('SET FOREIGN_KEY_CHECKS=0');
                try {
                    DB::table('utilisateurs')->where('id', $utilisateurId)->delete();
                } finally {
                    DB::statement('SET FOREIGN_KEY_CHECKS=1');
                }
            }
        }
    }

    /**
     * Parcourt les FK MySQL encore pointées vers cet utilisateur.
     */
    protected function detacherClesEtrangeresRestantes(int $utilisateurId): void
    {
        $remplacant = auth()->id() && (int) auth()->id() !== $utilisateurId
            ? (int) auth()->id()
            : static::query()
                ->where('id', '!=', $utilisateurId)
                ->whereIn('role', ['super_admin', 'admin', 'personnel_admin'])
                ->value('id');

        try {
            $refs = DB::select("
                SELECT k.TABLE_NAME as table_name, k.COLUMN_NAME as column_name
                FROM information_schema.KEY_COLUMN_USAGE k
                WHERE k.REFERENCED_TABLE_SCHEMA = DATABASE()
                  AND k.REFERENCED_TABLE_NAME = 'utilisateurs'
                  AND k.REFERENCED_COLUMN_NAME = 'id'
            ");
        } catch (\Throwable $e) {
            return;
        }

        foreach ($refs as $ref) {
            $table = $ref->table_name;
            $column = $ref->column_name;
            if ($table === 'utilisateurs' || !Schema::hasTable($table) || !Schema::hasColumn($table, $column)) {
                continue;
            }

            if (in_array($table, ['personnel_administration', 'enseignants', 'eleves', 'parents', 'notifications'], true)
                && $column === 'utilisateur_id') {
                DB::table($table)->where($column, $utilisateurId)->delete();
                continue;
            }

            try {
                DB::table($table)->where($column, $utilisateurId)->update([$column => null]);
            } catch (\Throwable $e) {
                if ($remplacant) {
                    try {
                        DB::table($table)->where($column, $utilisateurId)->update([$column => $remplacant]);
                    } catch (\Throwable $ignored) {
                    }
                }
            }
        }
    }

    /**
     * Libère les clés étrangères pointant vers cet utilisateur (dépenses, factures, etc.)
     * afin de permettre une suppression définitive sans contrainte 1451.
     */
    public function detacherReferencesAvantSuppression(?int $remplacantId = null): void
    {
        $utilisateurId = (int) $this->id;
        $remplacant = $remplacantId && $remplacantId !== $utilisateurId
            ? $remplacantId
            : (auth()->id() && auth()->id() !== $utilisateurId ? (int) auth()->id() : null);

        if (!$remplacant) {
            $remplacant = static::query()
                ->where('id', '!=', $utilisateurId)
                ->whereIn('role', ['super_admin', 'admin', 'personnel_admin'])
                ->value('id');
        }

        $colonnes = [
            ['depenses', 'approuve_par'],
            ['depenses', 'paye_par'],
            ['salaires_enseignants', 'calcule_par'],
            ['salaires_enseignants', 'valide_par'],
            ['salaires_enseignants', 'paye_par'],
            ['cartes_scolaires', 'emise_par'],
            ['cartes_scolaires', 'validee_par'],
            ['cartes_enseignants', 'emise_par'],
            ['cartes_enseignants', 'validee_par'],
            ['cartes_personnel_administration', 'emise_par'],
            ['cartes_personnel_administration', 'validee_par'],
            ['absences_enseignants', 'traite_par'],
            ['bons_salaire_enseignants', 'cree_par'],
            ['entrees', 'enregistre_par'],
            ['paiements', 'encaisse_par'],
            ['absences', 'saisi_par'],
            ['recus_rappel', 'genere_par'],
            ['absences_enseignants', 'saisi_par'],
            ['factures', 'genere_par'],
            ['test_mensuels', 'created_by'],
            ['documents', 'createur_id'],
            ['evenements', 'createur_id'],
        ];

        foreach ($colonnes as [$table, $column]) {
            if (!Schema::hasTable($table) || !Schema::hasColumn($table, $column)) {
                continue;
            }

            try {
                if ($remplacant) {
                    DB::table($table)->where($column, $utilisateurId)->update([$column => $remplacant]);
                } else {
                    DB::table($table)->where($column, $utilisateurId)->update([$column => null]);
                }
            } catch (\Throwable $e) {
                try {
                    DB::table($table)->where($column, $utilisateurId)->update([$column => null]);
                } catch (\Throwable $ignored) {
                }
            }
        }

        if (Schema::hasTable('messages')) {
            DB::table('messages')->where(function ($q) use ($utilisateurId) {
                $q->where('expediteur_id', $utilisateurId)
                  ->orWhere('destinataire_id', $utilisateurId);
            })->delete();
        }

        if (Schema::hasTable('notifications') && Schema::hasColumn('notifications', 'utilisateur_id')) {
            DB::table('notifications')->where('utilisateur_id', $utilisateurId)->delete();
        }

        if (Schema::hasTable('sessions') && Schema::hasColumn('sessions', 'user_id')) {
            DB::table('sessions')->where('user_id', $utilisateurId)->delete();
        }
    }

}