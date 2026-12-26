<?php

namespace App\Http\Controllers;

use App\Models\Enseignant;
use App\Models\PersonnelAdministration;
use App\Models\Utilisateur;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\Rule;

class AdminAccountController extends Controller
{
    /**
     * Display a listing of admin accounts.
     */
    public function index()
    {
        $rolesVisibles = ['personnel_admin'];
        if (auth()->user()?->isSuperAdmin()) {
            $rolesVisibles[] = 'admin';
        }

        $adminAccounts = PersonnelAdministration::with('utilisateur')
            ->visibleAuxAdmins()
            ->whereHas('utilisateur', function ($query) use ($rolesVisibles) {
                $query->whereIn('role', $rolesVisibles);
            })
            ->orderBy('created_at', 'desc')
            ->paginate(10);
            
        return view('admin.accounts.index', compact('adminAccounts'));
    }

    /**
     * Show the form for creating a new admin account.
     */
    public function create()
    {
        $permissions = $this->getAvailablePermissions();
        $profilsPoste = PersonnelAdministration::profils();
        $permissionsCycle = PersonnelAdministration::permissionsParDefautCycle();
        $enseignantsLien = $this->enseignantsPouvantDevenirAdmin();

        return view('admin.accounts.create', compact('permissions', 'profilsPoste', 'permissionsCycle', 'enseignantsLien'));
    }

    /**
     * Formulaire de création de l'administrateur principal (compte système uniquement).
     */
    public function createPrincipal()
    {
        Utilisateur::abortUnlessCanCreatePrincipalAdmin();

        return view('admin.accounts.create-principal');
    }

    /**
     * Enregistrer l'administrateur principal (tous les droits sauf le compte système).
     */
    public function storePrincipal(Request $request)
    {
        Utilisateur::abortUnlessCanCreatePrincipalAdmin();

        Utilisateur::libererEmailSiCompteAdminRecyclable($request->input('email'));

        $request->validate([
            'nom' => 'required|string|max:255',
            'prenom' => 'required|string|max:255',
            'email' => 'required|email|unique:utilisateurs,email',
            'telephone' => 'nullable|string|max:20',
            'sexe' => 'nullable|in:M,F',
            'date_naissance' => 'nullable|date',
            'adresse' => 'nullable|string|max:500',
            'poste' => 'nullable|string|max:255',
            'departement' => 'nullable|string|max:255',
            'date_embauche' => 'nullable|date',
            'salaire' => 'nullable|numeric|min:0',
            'observations' => 'nullable|string|max:1000',
            'photo_profil' => 'nullable|image|mimes:jpeg,png,jpg,gif|max:2048',
            'password' => 'required|string|min:8|confirmed',
        ], [
            'email.unique' => 'Cet email est déjà utilisé par un autre compte encore actif (élève, enseignant, parent ou administrateur).',
        ]);

        try {
            DB::beginTransaction();

            $utilisateur = Utilisateur::create([
                'nom' => $request->nom,
                'prenom' => $request->prenom,
                'email' => $request->email,
                'password' => $request->password,
                'telephone' => $request->telephone,
                'sexe' => $request->sexe,
                'date_naissance' => $request->date_naissance,
                'adresse' => $request->adresse,
                'role' => 'admin',
                'actif' => true,
            ]);

            $utilisateur->email_verified_at = now();
            $utilisateur->save();

            if ($request->hasFile('photo_profil')) {
                $photoPath = $request->file('photo_profil')->store('photos/admin', 'public');
                $utilisateur->update(['photo_profil' => $photoPath]);
            }

            PersonnelAdministration::create([
                'utilisateur_id' => $utilisateur->id,
                'poste' => $request->filled('poste') ? $request->poste : 'Administrateur Principal',
                'departement' => $request->filled('departement') ? $request->departement : 'Direction',
                'date_embauche' => $request->date_embauche ?: now(),
                'salaire' => $request->salaire,
                'statut' => 'actif',
                'permissions' => $this->getAllPermissionKeys(),
                'observations' => $request->observations
                    ?: 'Administrateur principal : tous les droits, sauf voir le compte système et créer un autre administrateur principal.',
            ]);

            DB::commit();

            return redirect()->route('admin.accounts.index')
                ->with('success', 'Compte administrateur principal créé avec succès.');
        } catch (\Exception $e) {
            DB::rollBack();

            return redirect()->back()
                ->withInput()
                ->with('error', 'Erreur lors de la création: ' . $e->getMessage());
        }
    }

    /**
     * Store a newly created admin account.
     */
    public function store(Request $request)
    {
        $clesPermissions = $this->getAllPermissionKeys();
        $utilisateurExistant = $this->resoudreEnseignantALier($request);

        if (!$utilisateurExistant) {
            Utilisateur::libererEmailSiCompteAdminRecyclable($request->input('email'));
        }

        $request->validate([
            'enseignant_id' => 'nullable|exists:enseignants,id',
            'nom' => 'required|string|max:255',
            'prenom' => 'required|string|max:255',
            'email' => [
                'required',
                'email',
                $utilisateurExistant
                    ? Rule::unique('utilisateurs', 'email')->ignore($utilisateurExistant->id)
                    : 'unique:utilisateurs,email',
            ],
            'telephone' => 'nullable|string|max:20',
            'sexe' => 'required|in:M,F',
            'date_naissance' => 'required|date',
            'adresse' => 'nullable|string|max:500',
            'profil_poste' => 'nullable|string|in:censeur,directeur_etudes,directeur_primaire,autre',
            'poste' => 'required|string|max:255',
            'departement' => 'nullable|string|max:255',
            'date_embauche' => 'required|date',
            'salaire' => 'nullable|numeric|min:0',
            'permissions' => 'nullable|array',
            'permissions.*' => 'string',
            'observations' => 'nullable|string|max:1000',
            'photo_profil' => 'nullable|image|mimes:jpeg,png,jpg,gif|max:2048',
            'password' => $utilisateurExistant ? 'nullable|string|min:8|confirmed' : 'required|string|min:8|confirmed',
        ], [
            'email.unique' => 'Cet email est déjà utilisé par un autre compte encore actif (élève, enseignant, parent ou administrateur).',
        ]);

        try {
            DB::transaction(function () use ($request, $clesPermissions, $utilisateurExistant) {
                if ($utilisateurExistant) {
                    $utilisateur = $utilisateurExistant;
                    $utilisateur->update([
                        'nom' => $request->nom,
                        'prenom' => $request->prenom,
                        'name' => trim($request->prenom . ' ' . $request->nom),
                        'email' => $request->email,
                        'telephone' => $request->telephone ?: $utilisateur->telephone,
                        'sexe' => $request->sexe,
                        'date_naissance' => $request->date_naissance ?: $utilisateur->date_naissance,
                        'adresse' => $request->adresse ?: $utilisateur->adresse,
                        'role' => 'personnel_admin',
                        'actif' => true,
                    ]);
                    if ($request->filled('password')) {
                        $utilisateur->update(['password' => $request->password]);
                    }
                } else {
                    $utilisateur = Utilisateur::create([
                        'nom' => $request->nom,
                        'prenom' => $request->prenom,
                        'name' => trim($request->prenom . ' ' . $request->nom),
                        'email' => $request->email,
                        'password' => $request->password,
                        'telephone' => $request->telephone,
                        'sexe' => $request->sexe,
                        'date_naissance' => $request->date_naissance,
                        'adresse' => $request->adresse,
                        'role' => 'personnel_admin',
                        'actif' => true,
                    ]);
                }

                $utilisateur->email_verified_at = $utilisateur->email_verified_at ?? now();
                $utilisateur->save();

                if ($request->hasFile('photo_profil')) {
                    $photoPath = $request->file('photo_profil')->store('photos/admin', 'public');
                    $utilisateur->update(['photo_profil' => $photoPath]);
                    \App\Helpers\ImageSyncHelper::syncImage($photoPath);
                }

                $permissions = array_values(array_intersect(
                    $request->input('permissions', []),
                    $clesPermissions
                ));
                $profil = PersonnelAdministration::resoudreProfil($request->profil_poste, $request->poste);
                if ($profil['cycle'] && empty($permissions)) {
                    $permissions = array_values(array_intersect(
                        PersonnelAdministration::permissionsParDefautCycle(),
                        $clesPermissions
                    ));
                }

                PersonnelAdministration::create([
                    'utilisateur_id' => $utilisateur->id,
                    'poste' => $profil['poste'] ?: $request->poste,
                    'cycle' => $profil['cycle'] ?? null,
                    'departement' => $request->departement,
                    'date_embauche' => $request->date_embauche,
                    'salaire' => $request->salaire,
                    'statut' => 'actif',
                    'permissions' => $permissions,
                    'observations' => $request->observations,
                ]);
            });

            return redirect()->route('admin.accounts.index')
                ->with('success', $utilisateurExistant
                    ? 'Profil administrateur ajouté à l’enseignant existant. Un seul compte (même e-mail).'
                    : 'Compte administrateur créé avec succès.');

        } catch (\Exception $e) {
            return redirect()->back()
                ->withInput()
                ->with('error', 'Erreur lors de la création: ' . $e->getMessage());
        }
    }

    /**
     * Display the specified admin account.
     */
    public function show(PersonnelAdministration $adminAccount)
    {
        $adminAccount->load('utilisateur.enseignants');
        $adminAccount->abortIfSystemAdmin();
        $permissions = $this->getAvailablePermissions();
        $enseignantsLien = $adminAccount->utilisateur && !$adminAccount->utilisateur->aProfilEnseignant()
            ? $this->enseignantsPouvantDevenirAdmin()
            : collect();

        return view('admin.accounts.show', compact('adminAccount', 'permissions', 'enseignantsLien'));
    }

    /**
     * Fusionner un compte enseignant déjà existant avec ce compte admin.
     */
    public function lierEnseignant(Request $request, PersonnelAdministration $adminAccount)
    {
        $adminAccount->load('utilisateur');
        $adminAccount->abortIfSystemAdmin();

        if (!auth()->user()->hasPermission('admin.accounts.edit')) {
            return redirect()->back()->with('error', 'Vous n\'êtes pas autorisé à lier les comptes.');
        }

        $utilisateur = $adminAccount->utilisateur;
        if (!$utilisateur) {
            return redirect()->back()->with('error', 'Ce compte administrateur n’est plus lié à un utilisateur.');
        }

        $request->validate([
            'enseignant_id' => 'required|exists:enseignants,id',
        ]);

        $enseignant = Enseignant::with('utilisateur')->findOrFail($request->enseignant_id);
        $source = $enseignant->utilisateur;

        if (!$source || !$source->peutRecevoirProfilPersonnelAdmin()) {
            return redirect()->back()->with('error', 'Cet enseignant ne peut pas être fusionné avec ce compte.');
        }

        if ($utilisateur->aProfilEnseignant() && !$utilisateur->peutRecevoirProfilEnseignant()) {
            return redirect()->back()->with('error', 'Ce compte admin a déjà un profil enseignant pour l’année en cours.');
        }

        try {
            DB::transaction(function () use ($utilisateur, $source) {
                $utilisateur->fusionnerProfilEnseignantDepuis($source);
            });
        } catch (\Throwable $e) {
            return redirect()->back()->with('error', $e->getMessage());
        }

        return redirect()->route('admin.accounts.show', $adminAccount)
            ->with('success', 'Comptes fusionnés : un seul login (e-mail administrateur). L’ancien e-mail enseignant est libéré.');
    }

    /**
     * Show the form for editing the specified admin account.
     */
    public function edit(PersonnelAdministration $adminAccount)
    {
        $adminAccount->load('utilisateur');
        $adminAccount->abortIfSystemAdmin();

        $utilisateur = $adminAccount->utilisateur;
        if (!$utilisateur) {
            return redirect()->route('admin.accounts.index')
                ->with('error', 'Ce compte administrateur n’est plus lié à un utilisateur.');
        }

        $profilsPoste = PersonnelAdministration::profils();
        $profilActuel = old(
            'profil_poste',
            PersonnelAdministration::cleProfilDepuisPoste($adminAccount->poste)
        );
        if ($adminAccount->cycle && $profilActuel === 'autre') {
            foreach ($profilsPoste as $cle => $profil) {
                if (($profil['cycle'] ?? null) === $adminAccount->cycle) {
                    $profilActuel = $cle;
                    break;
                }
            }
        }

        $photoUrl = null;
        if ($utilisateur->photo_profil && Storage::disk('public')->exists($utilisateur->photo_profil)) {
            $photoUrl = asset('storage/' . $utilisateur->photo_profil);
        }

        $initiales = strtoupper(substr($utilisateur->prenom ?? '', 0, 1) . substr($utilisateur->nom ?? '', 0, 1)) ?: '?';
        $statut = old('statut', $adminAccount->statut ?? 'actif');
        $dateNaissance = old('date_naissance', optional($utilisateur->date_naissance)->format('Y-m-d'));
        $dateEmbauche = old('date_embauche', optional($adminAccount->date_embauche)->format('Y-m-d'));

        return view('admin.accounts.edit', compact(
            'adminAccount',
            'utilisateur',
            'profilsPoste',
            'profilActuel',
            'photoUrl',
            'initiales',
            'statut',
            'dateNaissance',
            'dateEmbauche'
        ));
    }

    /**
     * Update the specified admin account.
     */
    public function update(Request $request, PersonnelAdministration $adminAccount)
    {
        $adminAccount->load('utilisateur');
        $adminAccount->abortIfSystemAdmin();

        $utilisateur = $adminAccount->utilisateur;
        if (!$utilisateur) {
            return redirect()->route('admin.accounts.index')
                ->with('error', 'Ce compte administrateur n’est plus lié à un utilisateur.');
        }

        $request->validate([
            'nom' => 'required|string|max:255',
            'prenom' => 'required|string|max:255',
            'email' => 'required|email|unique:utilisateurs,email,' . $utilisateur->id,
            'telephone' => 'nullable|string|max:20',
            'sexe' => 'nullable|in:M,F',
            'date_naissance' => 'nullable|date',
            'adresse' => 'nullable|string|max:500',
            'profil_poste' => 'nullable|string|in:censeur,directeur_etudes,directeur_primaire,autre',
            'poste' => 'required|string|max:255',
            'departement' => 'nullable|string|max:255',
            'date_embauche' => 'required|date',
            'salaire' => 'nullable|numeric|min:0',
            'statut' => 'required|in:actif,inactif,suspendu',
            'observations' => 'nullable|string|max:1000',
            'photo_profil' => 'nullable|image|mimes:jpeg,png,jpg,gif|max:2048'
        ]);

        try {
            DB::transaction(function () use ($request, $adminAccount, $utilisateur) {
                $utilisateur->update([
                    'nom' => $request->nom,
                    'prenom' => $request->prenom,
                    'name' => trim($request->prenom . ' ' . $request->nom),
                    'email' => $request->email,
                    'telephone' => $request->telephone,
                    'sexe' => $request->sexe,
                    'date_naissance' => $request->date_naissance,
                    'adresse' => $request->adresse,
                    'actif' => $request->statut === 'actif',
                ]);

                if ($request->hasFile('photo_profil')) {
                    if ($utilisateur->photo_profil) {
                        Storage::disk('public')->delete($utilisateur->photo_profil);
                    }

                    $photoPath = $request->file('photo_profil')->store('photos/admin', 'public');
                    $utilisateur->update(['photo_profil' => $photoPath]);
                    \App\Helpers\ImageSyncHelper::syncImage($photoPath);
                }

                $profil = PersonnelAdministration::resoudreProfil($request->profil_poste, $request->poste);
                $adminAccount->update([
                    'poste' => $profil['poste'] ?: $request->poste,
                    'cycle' => $profil['cycle'] ?? null,
                    'departement' => $request->departement,
                    'date_embauche' => $request->date_embauche,
                    'salaire' => $request->salaire,
                    'statut' => $request->statut,
                    'observations' => $request->observations,
                ]);
            });

            return redirect()->route('admin.accounts.index')
                ->with('success', 'Compte administrateur mis à jour avec succès');

        } catch (\Exception $e) {
            return redirect()->back()
                ->withInput()
                ->with('error', 'Erreur lors de la mise à jour: ' . $e->getMessage());
        }
    }

    /**
     * Remove the specified admin account.
     */
    public function destroy(PersonnelAdministration $adminAccount)
    {
        $adminAccount->load('utilisateur');
        $adminAccount->abortIfSystemAdmin();

        if (auth()->id() === $adminAccount->utilisateur_id) {
            return redirect()->back()
                ->with('error', 'Vous ne pouvez pas supprimer votre propre compte.');
        }

        try {
            $nom = trim(($adminAccount->utilisateur->nom ?? '') . ' ' . ($adminAccount->utilisateur->prenom ?? ''));

            DB::transaction(function () use ($adminAccount) {
                $utilisateur = $adminAccount->utilisateur;

                if ($utilisateur) {
                    $utilisateur->supprimerDefinitivementCompteAdmin();
                    return;
                }

                if (method_exists($adminAccount, 'cartesPersonnelAdministration')) {
                    $adminAccount->cartesPersonnelAdministration()->delete();
                }
                $adminAccount->delete();
            });

            return redirect()->route('admin.accounts.index')
                ->with('success', 'Le compte administrateur' . ($nom ? ' de ' . $nom : '') . ' a été supprimé définitivement.');

        } catch (\Exception $e) {
            return redirect()->back()
                ->with('error', 'Erreur lors de la suppression: ' . $e->getMessage());
        }
    }

    /**
     * Gérer les permissions d'un compte administrateur
     */
    public function managePermissions(PersonnelAdministration $adminAccount)
    {
        // Vérifier l'authentification
        if (!auth()->check()) {
            return redirect()->route('login')->with('error', 'Vous devez être connecté pour accéder à cette page.');
        }
        
        // Vérifier les permissions
        if (!auth()->user()->hasPermission('admin.accounts.edit')) {
            return redirect()->back()->with('error', 'Vous n\'êtes pas autorisé à gérer les permissions.');
        }
        
        $adminAccount->load('utilisateur');
        $adminAccount->abortIfSystemAdmin();
        $permissions = $this->getAvailablePermissions();
        return view('admin.accounts.permissions', compact('adminAccount', 'permissions'));
    }

    /**
     * Mettre à jour les permissions
     */
    public function updatePermissions(Request $request, PersonnelAdministration $adminAccount)
    {
        // Vérifier l'authentification
        if (!auth()->check()) {
            return redirect()->route('login')->with('error', 'Vous devez être connecté pour effectuer cette action.');
        }
        
        // Vérifier les permissions
        if (!auth()->user()->hasPermission('admin.accounts.edit')) {
            return redirect()->back()->with('error', 'Vous n\'êtes pas autorisé à modifier les permissions.');
        }

        $adminAccount->load('utilisateur');
        $adminAccount->abortIfSystemAdmin();
        
        // Gérer l'erreur CSRF 419
        if ($request->session()->has('errors') && $request->session()->get('errors')->has('_token')) {
            return redirect()->back()->with('error', 'Session expirée. Veuillez réessayer.');
        }
        
        $request->validate([
            'permissions' => 'nullable|array',
            'permissions.*' => 'string|in:' . implode(',', $this->getAllPermissionKeys())
        ]);

        $permissions = array_values(array_filter(
            $request->input('permissions', []),
            fn ($value) => !empty($value)
        ));

        $adminAccount->update([
            'permissions' => $permissions
        ]);

        return redirect()->route('admin.accounts.index')
            ->with('success', 'Permissions mises à jour pour ' . $adminAccount->utilisateur->nom . ' ' . $adminAccount->utilisateur->prenom . '.');
    }

    /**
     * Réinitialiser le mot de passe
     */
    public function resetPassword(PersonnelAdministration $adminAccount)
    {
        $adminAccount->load('utilisateur');
        $adminAccount->abortIfSystemAdmin();

        $newPassword = 'admin123';
        $adminAccount->utilisateur->update([
            'password' => $newPassword
        ]);

        return redirect()->back()
            ->with('success', 'Mot de passe réinitialisé. Nouveau mot de passe: ' . $newPassword);
    }

    /**
     * Activer/Désactiver un compte
     */
    public function toggleStatus(PersonnelAdministration $adminAccount)
    {
        $adminAccount->load('utilisateur');
        $adminAccount->abortIfSystemAdmin();

        $newStatus = $adminAccount->statut === 'actif' ? 'inactif' : 'actif';
        $adminAccount->update(['statut' => $newStatus]);
        $adminAccount->utilisateur->update(['actif' => $newStatus === 'actif']);

        $message = $newStatus === 'actif' ? 'Compte activé' : 'Compte désactivé';
        return redirect()->back()->with('success', $message . ' avec succès');
    }

    /**
     * Enseignants sans profil admin, pour éviter un second compte.
     */
    private function enseignantsPouvantDevenirAdmin()
    {
        $anneeId = \App\Models\AnneeScolaire::anneeActive()?->id;

        $query = Enseignant::with('utilisateur')
            ->whereHas('utilisateur', function ($q) {
                $q->where('role', 'teacher')
                    ->whereDoesntHave('personnelAdministration');
            });

        if ($anneeId) {
            $query->where('annee_scolaire_id', $anneeId);
        }

        return $query->get()->unique('utilisateur_id')->values();
    }

    private function resoudreEnseignantALier(Request $request): ?Utilisateur
    {
        if ($request->filled('enseignant_id')) {
            $enseignant = Enseignant::with('utilisateur')->find($request->enseignant_id);
            $utilisateur = $enseignant?->utilisateur;
            if ($utilisateur && $utilisateur->peutRecevoirProfilPersonnelAdmin()) {
                return $utilisateur;
            }
        }

        if ($request->filled('email')) {
            $utilisateur = Utilisateur::where('email', $request->email)->first();
            if ($utilisateur && $utilisateur->peutRecevoirProfilPersonnelAdmin()) {
                return $utilisateur;
            }
        }

        return null;
    }

    /**
     * Obtenir toutes les permissions disponibles
     */
    private function getAvailablePermissions()
    {
        return [
            'Gestion des utilisateurs' => [
                'utilisateurs.view' => 'Voir les utilisateurs',
                'utilisateurs.create' => 'Créer des utilisateurs',
                'utilisateurs.edit' => 'Modifier les utilisateurs',
                'utilisateurs.delete' => 'Supprimer les utilisateurs',
            ],
            'Gestion des élèves' => [
                'eleves.view' => 'Voir les élèves',
                'eleves.create' => 'Créer des élèves',
                'eleves.edit' => 'Modifier les élèves',
                'eleves.delete' => 'Supprimer les élèves',
            ],
            'Gestion des enseignants' => [
                'enseignants.view' => 'Voir les enseignants',
                'enseignants.create' => 'Créer des enseignants',
                'enseignants.edit' => 'Modifier les enseignants',
                'enseignants.delete' => 'Supprimer les enseignants',
                'enseignants.salaires' => 'Gérer les salaires des enseignants',
            ],
            'Gestion des salaires' => [
                'salaires.view' => 'Voir les salaires',
                'salaires.create' => 'Créer des salaires',
                'salaires.edit' => 'Modifier les salaires',
                'salaires.delete' => 'Supprimer les salaires',
                'salaires.valider' => 'Valider les salaires',
                'salaires.payer' => 'Payer les salaires',
                'salaires.rapports' => 'Voir les rapports de salaires',
            ],
            'Gestion des classes' => [
                'classes.view' => 'Voir les classes',
                'classes.create' => 'Créer des classes',
                'classes.edit' => 'Modifier les classes',
                'classes.delete' => 'Supprimer les classes',
            ],
            'Gestion des matières' => [
                'matieres.view' => 'Voir les matières',
                'matieres.create' => 'Créer des matières',
                'matieres.edit' => 'Modifier les matières',
                'matieres.delete' => 'Supprimer les matières',
            ],
            'Emploi du temps' => [
                'emplois_temps.view' => 'Voir les emplois du temps',
                'emplois_temps.create' => 'Créer les emplois du temps',
                'emplois_temps.edit' => 'Modifier les emplois du temps',
                'emplois_temps.delete' => 'Supprimer les emplois du temps',
            ],
            'Gestion des absences' => [
                'absences.view' => 'Voir les absences',
                'absences.create' => 'Saisir des absences',
                'absences.edit' => 'Modifier les absences',
                'absences.delete' => 'Supprimer les absences',
                'absences-enseignants.view' => 'Voir les absences enseignants',
                'absences-enseignants.create' => 'Saisir les absences enseignants',
                'absences-enseignants.edit' => 'Justifier / valider les absences enseignants',
                'absences-enseignants.delete' => 'Supprimer les absences enseignants',
            ],
            'Gestion des notes' => [
                'notes.view' => 'Voir les notes',
                'notes.create' => 'Saisir des notes',
                'notes.edit' => 'Modifier les notes',
                'notes.delete' => 'Supprimer les notes',
                'notes.bulletins' => 'Générer les bulletins',
            ],
            'Gestion des paiements' => [
                'paiements.view' => 'Voir les paiements',
                'paiements.create' => 'Enregistrer des paiements',
                'paiements.edit' => 'Modifier les paiements',
                'paiements.delete' => 'Supprimer les paiements',
            ],
            'Comptabilité' => [
                'comptabilite.view' => 'Voir la comptabilité',
                'comptabilite.rapports' => 'Voir les rapports comptables',
                'comptabilite.entrees' => 'Voir les entrées',
                'comptabilite.sorties' => 'Voir les sorties',
                'entrees.view' => 'Voir les entrées',
                'entrees.create' => 'Créer des entrées',
                'entrees.edit' => 'Modifier les entrées',
                'entrees.delete' => 'Supprimer les entrées',
                'depenses.view' => 'Voir les dépenses',
                'depenses.create' => 'Créer des dépenses',
                'depenses.edit' => 'Modifier les dépenses',
                'depenses.delete' => 'Supprimer les dépenses',
            ],
            'Rapports' => [
                'rapports.view' => 'Voir les rapports',
                'rapports.financiers' => 'Rapports financiers',
                'rapports.eleves' => 'Rapports élèves',
                'rapports.enseignants' => 'Rapports enseignants',
            ],
            'Statistiques' => [
                'statistiques.view' => 'Voir les statistiques',
                'statistiques.financieres' => 'Statistiques financières',
                'statistiques.absences' => 'Statistiques des absences',
            ],
            'Cartes scolaires' => [
                'cartes-scolaires.view' => 'Voir les cartes scolaires',
                'cartes-scolaires.create' => 'Créer des cartes scolaires',
                'cartes-scolaires.edit' => 'Modifier les cartes scolaires',
                'cartes-scolaires.delete' => 'Supprimer les cartes scolaires',
            ],
            'Cartes enseignants' => [
                'cartes-enseignants.view' => 'Voir les cartes enseignants',
                'cartes-enseignants.create' => 'Créer des cartes enseignants',
                'cartes-enseignants.edit' => 'Modifier les cartes enseignants',
                'cartes-enseignants.delete' => 'Supprimer les cartes enseignants',
            ],
            'Notifications' => [
                'notifications.view' => 'Voir les notifications',
                'notifications.create' => 'Créer des notifications',
                'notifications.edit' => 'Modifier les notifications',
                'notifications.delete' => 'Supprimer les notifications',
            ],
            'Tarifs' => [
                'tarifs.view' => 'Voir les tarifs',
                'tarifs.create' => 'Créer des tarifs',
                'tarifs.edit' => 'Modifier les tarifs',
                'tarifs.delete' => 'Supprimer les tarifs',
            ],
            'Administration' => [
                'admin.accounts.view' => 'Voir les comptes administrateurs',
                'admin.accounts.create' => 'Créer des comptes administrateurs',
                'admin.accounts.edit' => 'Modifier les comptes administrateurs',
                'admin.accounts.delete' => 'Supprimer les comptes administrateurs',
                'admin.accounts.permissions' => 'Gérer les permissions des comptes administrateurs',
            ],
            'Établissement' => [
                'etablissement.view' => 'Voir les informations de l\'établissement',
                'etablissement.edit' => 'Modifier les informations de l\'établissement',
            ],
            'Années scolaires' => [
                'annees_scolaires.view' => 'Voir les années scolaires',
                'annees_scolaires.create' => 'Créer des années scolaires',
                'annees_scolaires.edit' => 'Modifier les années scolaires',
                'annees_scolaires.delete' => 'Supprimer les années scolaires',
            ]
        ];
    }

    /**
     * Obtenir toutes les clés de permissions pour la validation
     */
    public function getAllPermissionKeys()
    {
        $permissions = $this->getAvailablePermissions();
        $keys = [];
        
        foreach ($permissions as $category => $perms) {
            foreach ($perms as $key => $label) {
                $keys[] = $key;
            }
        }
        
        return $keys;
    }
}
