<?php

namespace App\Http\Controllers;

use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use App\Models\AnneeScolaire;
use App\Models\Classe;
use App\Models\Eleve;
use App\Models\Matiere;
use App\Models\Absence;
use App\Models\Note;
use App\Models\TestMensuel;
use Illuminate\Support\Facades\DB;

class TeacherController extends Controller
{
    /**
     * Classes assignées via l'emploi du temps de l'année active.
     */
    private function classesDepuisEmploiTemps($enseignant)
    {
        $anneeId = AnneeScolaire::anneeActive()?->id;

        return Classe::actif()
            ->whereHas('emploisTemps', function ($query) use ($enseignant, $anneeId) {
                $query->where('enseignant_id', $enseignant->id)
                    ->where('actif', true)
                    ->when($anneeId, fn ($q) => $q->where('annee_scolaire_id', $anneeId));
            })
            ->with(['eleves' => function ($q) use ($anneeId) {
                $q->when($anneeId, fn ($qq) => $qq->where('annee_scolaire_id', $anneeId))
                    ->with('utilisateur');
            }])
            ->get();
    }

    private function enseignantAAccesClasse($enseignant, Classe $classe): bool
    {
        return $classe->emploisTemps()
            ->where('enseignant_id', $enseignant->id)
            ->actif()
            ->pourAnneeActive()
            ->exists();
    }

    private function matieresDepuisEmploiTemps($enseignant, Classe $classe)
    {
        return Matiere::actif()
            ->whereHas('emploisTemps', function ($query) use ($enseignant, $classe) {
                $query->where('enseignant_id', $enseignant->id)
                    ->where('classe_id', $classe->id)
                    ->actif()
                    ->pourAnneeActive();
            })
            ->orderBy('nom')
            ->get();
    }

    /**
     * Afficher la liste des élèves de l'enseignant
     */
    public function mesEleves()
    {
        $user = Auth::user();
        $enseignant = $user->enseignant;
        
        if (!$enseignant) {
            abort(403, 'Profil enseignant non trouvé');
        }

        $classes = $this->classesDepuisEmploiTemps($enseignant);

        $eleves = collect();
        foreach ($classes as $classe) {
            $eleves = $eleves->merge($classe->eleves);
        }

        $eleves = $eleves->unique('id');

        return view('teacher.mes-eleves', compact('eleves', 'classes'));
    }

    /**
     * Afficher les classes de l'enseignant
     */
    public function classes()
    {
        $user = Auth::user();
        $enseignant = $user->enseignant;
        
        if (!$enseignant) {
            abort(403, 'Profil enseignant non trouvé');
        }

        $classes = $this->classesDepuisEmploiTemps($enseignant);

        return view('teacher.classes', compact('classes'));
    }

    /**
     * Afficher les élèves d'une classe spécifique
     */
    public function elevesClasse($classeId)
    {
        $user = Auth::user();
        $enseignant = $user->enseignant;
        
        if (!$enseignant) {
            abort(403, 'Profil enseignant non trouvé');
        }

        $anneeId = AnneeScolaire::anneeActive()?->id;
        $classe = Classe::with(['eleves' => function ($q) use ($anneeId) {
            $q->when($anneeId, fn ($qq) => $qq->where('annee_scolaire_id', $anneeId))
                ->with('utilisateur');
        }])->findOrFail($classeId);
        
        if (!$this->enseignantAAccesClasse($enseignant, $classe)) {
            abort(403, 'Vous n\'avez pas accès à cette classe.');
        }

        return view('teacher.eleves-classe', compact('classe'));
    }

    /**
     * Afficher l'emploi du temps de l'enseignant
     */
    public function emploiTemps()
    {
        try {
            $user = Auth::user();
            $enseignant = $user->enseignant;
            
            if (!$enseignant) {
                \Log::error('Profil enseignant non trouvé', ['user_id' => $user->id]);
                abort(403, 'Profil enseignant non trouvé');
            }

            // Récupérer l'année scolaire active
            $anneeScolaireActive = \App\Models\AnneeScolaire::anneeActive();
            
            if (!$anneeScolaireActive) {
                $emploisTemps = collect();
                return view('teacher.emploi-temps', compact('emploisTemps'))
                    ->with('error', 'Aucune année scolaire active trouvée.');
            }

            $emploisTemps = $enseignant->emploisTemps()
                ->pourAnneeScolaire($anneeScolaireActive->id)
                ->with(['classe', 'matiere'])
                ->actif()
                ->orderBy('jour_semaine')
                ->orderBy('heure_debut')
                ->get();

            return view('teacher.emploi-temps', compact('emploisTemps', 'anneeScolaireActive'));
            
        } catch (\Exception $e) {
            \Log::error('Erreur lors du chargement de l\'emploi du temps enseignant', [
                'user_id' => auth()->id(),
                'error' => $e->getMessage(),
                'trace' => $e->getTraceAsString()
            ]);
            
            return view('teacher.emploi-temps', ['emploisTemps' => collect()])
                ->with('error', 'Erreur lors du chargement de l\'emploi du temps. Veuillez contacter l\'administrateur.');
        }
    }

    /**
     * Afficher le formulaire de saisie des absences
     */
    public function saisirAbsences()
    {
        $user = Auth::user();
        $enseignant = $user->enseignant;
        
        if (!$enseignant) {
            abort(403, 'Profil enseignant non trouvé');
        }

        $classes = $this->classesDepuisEmploiTemps($enseignant);

        return view('teacher.saisir-absences', compact('classes'));
    }

    /**
     * Afficher le formulaire de saisie des absences pour une classe spécifique
     */
    public function saisirAbsencesClasse($classeId)
    {
        $user = Auth::user();
        $enseignant = $user->enseignant;
        
        if (!$enseignant) {
            abort(403, 'Profil enseignant non trouvé');
        }

        $anneeId = AnneeScolaire::anneeActive()?->id;
        $classe = Classe::with(['eleves' => function ($q) use ($anneeId) {
            $q->when($anneeId, fn ($qq) => $qq->where('annee_scolaire_id', $anneeId))
                ->with('utilisateur');
        }])->findOrFail($classeId);
        
        if (!$this->enseignantAAccesClasse($enseignant, $classe)) {
            abort(403, 'Vous n\'avez pas accès à cette classe.');
        }

        return view('teacher.saisir-absences-classe', compact('classe'));
    }

    /**
     * Enregistrer les absences
     */
    public function storeAbsences(Request $request)
    {
        $request->validate([
            'classe_id' => 'required|exists:classes,id',
            'date_absence' => 'required|date',
            'absences' => 'required|array',
            'absences.*.eleve_id' => 'required|exists:eleves,id',
            'absences.*.present' => 'required|in:0,1',
            'absences.*.justifie' => 'nullable|in:1',
            'absences.*.motif' => 'nullable|string|max:500',
        ]);

        $user = Auth::user();
        $enseignant = $user->enseignant;
        
        if (!$enseignant) {
            abort(403, 'Profil enseignant non trouvé');
        }

        try {
            DB::transaction(function() use ($request, $enseignant) {
                $absencesEnregistrees = 0;
                
                foreach ($request->absences as $index => $absenceData) {
                    // Vérifier si l'élève est présent (radio button sélectionné)
                    $isPresent = isset($absenceData['present']) && $absenceData['present'] == '1';
                    
                    // Debug: logger les valeurs reçues
                    \Log::info("Élève {$index}: present=" . ($absenceData['present'] ?? 'null') . ", isPresent=" . ($isPresent ? 'true' : 'false'));
                    
                    if (!$isPresent) {
                        Absence::create([
                            'eleve_id' => $absenceData['eleve_id'],
                            'matiere_id' => null, // Pas de matière spécifique pour l'appel général
                            'date_absence' => $request->date_absence,
                            'motif' => $absenceData['motif'] ?? null,
                            'statut' => isset($absenceData['justifie']) && $absenceData['justifie'] == '1' ? 'justifiee' : 'non_justifiee',
                            'saisi_par' => $enseignant->utilisateur_id
                        ]);
                        $absencesEnregistrees++;
                    }
                }
                
                \Log::info("Total absences enregistrées: {$absencesEnregistrees}");
            });

            return redirect()->route('teacher.absences')
                ->with('success', 'Absences enregistrées avec succès');
                
        } catch (\Exception $e) {
            return redirect()->back()
                ->with('error', 'Erreur lors de l\'enregistrement des absences: ' . $e->getMessage())
                ->withInput();
        }
    }

    /**
     * Afficher le formulaire de saisie des notes pour une classe
     */
    public function saisirNotes($classeId)
    {
        $user = Auth::user();
        $enseignant = $user->enseignant;
        
        if (!$enseignant) {
            abort(403, 'Profil enseignant non trouvé');
        }

        $classe = Classe::findOrFail($classeId);
        
        if (!$this->enseignantAAccesClasse($enseignant, $classe)) {
            abort(403, 'Vous n\'avez pas accès à cette classe.');
        }
        
        // Même périmètre que l'admin : élèves de l'année scolaire active uniquement
        $anneeScolaireActive = AnneeScolaire::anneeActive();
        $elevesQuery = Eleve::where('eleves.classe_id', $classe->id)
            ->where('eleves.actif', true);
        if ($anneeScolaireActive) {
            $elevesQuery->where('eleves.annee_scolaire_id', $anneeScolaireActive->id);
        }
        $eleves = $elevesQuery->join('utilisateurs', 'eleves.utilisateur_id', '=', 'utilisateurs.id')
            ->orderBy('utilisateurs.prenom', 'asc')
            ->orderBy('utilisateurs.nom', 'asc')
            ->select('eleves.*')
            ->with('utilisateur')
            ->get();
        
        $classe->setRelation('eleves', $eleves);
        
        $matieres = $this->matieresDepuisEmploiTemps($enseignant, $classe);
        
        if ($matieres->isEmpty()) {
            return redirect()->route('teacher.classes')
                ->with('error', 'Vous n\'avez aucune matière assignée dans cette classe selon votre emploi du temps.');
        }
            
        $enseignants = collect([$enseignant]);

        $notesMensuellesCarte = [];
        $anneeDebutNotesMensuelles = null;
        if ($anneeScolaireActive && !$classe->isPrimaire()) {
            $notesMensuellesCarte = TestMensuel::carteNotesMensuellesPourClasse((int) $classe->id, $anneeScolaireActive);
            $anneeDebutNotesMensuelles = (int) optional($anneeScolaireActive->date_debut)->year;
        }

        return view('teacher.saisir-notes', compact(
            'classe',
            'matieres',
            'enseignants',
            'notesMensuellesCarte',
            'anneeDebutNotesMensuelles'
        ));
    }

    /**
     * Enregistrer les notes
     */
    public function storeNotes(Request $request)
    {
        $request->validate([
            'classe_id' => 'required|exists:classes,id',
            'periode' => 'required|in:trimestre1,trimestre2,trimestre3',
            'type_evaluation' => 'required|in:devoir,controle,examen,oral,tp',
            'date_evaluation' => 'required|date',
            'notes' => 'required|array',
            'notes.*.eleve_id' => 'required|exists:eleves,id',
            'notes.*.matiere_id' => 'nullable|exists:matieres,id',
            'notes.*.note_cours' => 'nullable|numeric|min:0|max:20',
            'notes.*.note_composition' => 'nullable|numeric|min:0|max:20',
            'notes.*.coefficient' => 'nullable|numeric|min:1|max:10',
            'notes.*.commentaire' => 'nullable|string|max:500',
        ]);

        $user = Auth::user();
        $enseignant = $user->enseignant;
        
        if (!$enseignant) {
            abort(403, 'Profil enseignant non trouvé');
        }

        $classe = Classe::findOrFail($request->classe_id);

        if (!$this->enseignantAAccesClasse($enseignant, $classe)) {
            abort(403, 'Vous n\'avez pas accès à cette classe.');
        }

        $isPrimaire = $classe->isPrimaire();
        $noteMax = $isPrimaire ? 10 : 20;
        $niveauTexte = $isPrimaire ? 'primaire/préscolaire' : 'collège/lycée';
        
        // Validation supplémentaire selon le niveau
        foreach ($request->notes as $index => $noteData) {
            if (isset($noteData['note_cours']) && $noteData['note_cours'] !== null && $noteData['note_cours'] > $noteMax) {
                return redirect()->back()
                    ->with('error', "⚠️ Erreur : Une note de cours supérieure à {$noteMax} a été détectée. La note maximale pour le {$niveauTexte} est {$noteMax}.")
                    ->withInput();
            }
            if (isset($noteData['note_composition']) && $noteData['note_composition'] !== null && $noteData['note_composition'] > $noteMax) {
                return redirect()->back()
                    ->with('error', "⚠️ Erreur : Une note de composition supérieure à {$noteMax} a été détectée. La note maximale pour le {$niveauTexte} est {$noteMax}.")
                    ->withInput();
            }
        }

        // Validation pour éviter les doublons de notes
        $validationDoublons = $this->validerDoublonsNotes($request->notes, $isPrimaire, $request->input('periode', 'trimestre1'));
        if ($validationDoublons !== true) {
            // Log de débogage
            \Log::info('Validation doublons bloquée - Teacher: ' . auth()->user()->email . ' - Erreur: ' . $validationDoublons);
            \Log::info('Notes reçues: ', $request->notes);
            
            return redirect()->back()
                ->with('error', 'les notes de cette matier a été déjà enregistrée rendez vous a la direction pour une modification')
                ->withInput();
        }

        try {
            
            DB::transaction(function() use ($request, $enseignant, $isPrimaire) {
                foreach ($request->notes as $noteData) {
                    // Vérifier qu'une matière et un coefficient sont sélectionnés
                    if (!empty($noteData['matiere_id']) && !empty($noteData['coefficient'])) {
                        // Déterminer les notes
                        $noteCours = !empty($noteData['note_cours']) ? $noteData['note_cours'] : null;
                        $noteComposition = !empty($noteData['note_composition']) ? $noteData['note_composition'] : null;
                        
                        // Si aucune note n'est saisie, utiliser la note par défaut 0.00
                        if ($noteCours === null && $noteComposition === null) {
                            $noteCours = 00;
                            $noteComposition = 0.00;
                        }
                        
                        // Calculer la note finale selon le niveau
                        if ($isPrimaire) {
                            // Pour primaire : note finale = note composition
                            $noteFinale = $noteComposition ?? null;
                        } else {
                            // Pour collège/lycée : (Note Cours + (Note Composition * 2)) / 3
                            if ($noteCours === null && $noteComposition === null) {
                                $noteFinale = null;
                            } elseif ($noteCours === null) {
                                $noteFinale = $noteComposition;
                            } elseif ($noteComposition === null) {
                                $noteFinale = $noteCours;
                            } else {
                                $noteFinale = ($noteCours + ($noteComposition * 2)) / 3;
                            }
                        }
                        
                        Note::create([
                            'eleve_id' => $noteData['eleve_id'],
                            'matiere_id' => $noteData['matiere_id'],
                            'enseignant_id' => $enseignant->id,
                            'note_cours' => $noteCours,
                            'note_composition' => $noteComposition,
                            'note_finale' => $noteFinale,
                            'note_sur' => $noteFinale ?? 20,
                            'coefficient' => $noteData['coefficient'],
                            'commentaire' => $noteData['commentaire'] ?? null,
                            'date_evaluation' => $request->date_evaluation,
                            'type_evaluation' => $request->type_evaluation,
                            'periode' => $request->periode
                        ]);
                    }
                }
            });

            return redirect()->route('teacher.mes-eleves')
                ->with('success', 'Notes enregistrées avec succès');
                
        } catch (\Exception $e) {
            return redirect()->back()
                ->with('error', 'Erreur lors de l\'enregistrement des notes: ' . $e->getMessage())
                ->withInput();
        }
    }

    /**
     * Afficher le profil d'un élève (pour modal AJAX)
     */
    public function profilEleve($eleveId)
    {
        $user = Auth::user();
        $enseignant = $user->enseignant;
        
        if (!$enseignant) {
            abort(403, 'Profil enseignant non trouvé');
        }

        // Récupérer l'élève avec ses informations
        $eleve = Eleve::with(['utilisateur', 'classe', 'notes.matiere', 'absences'])
            ->findOrFail($eleveId);

        // Vérifier que l'enseignant a accès à cet élève (EDT année active)
        $hasAccess = Classe::whereHas('emploisTemps', function ($query) use ($enseignant) {
            $query->where('enseignant_id', $enseignant->id)
                ->actif()
                ->pourAnneeActive();
        })->whereHas('eleves', function ($query) use ($eleveId) {
            $query->where('id', $eleveId);
        })->exists();

        if (!$hasAccess) {
            abort(403, 'Vous n\'avez pas accès à ce profil d\'élève');
        }

        // Récupérer les statistiques de l'élève
        $statistiques = [
            'notes_count' => $eleve->notes->count(),
            'absences_count' => $eleve->absences->count(),
            'moyenne_generale' => $eleve->notes->avg('note') ?? 0,
            'derniere_absence' => $eleve->absences->sortByDesc('date_absence')->first()
        ];

        if (request()->ajax()) {
            return view('teacher.partials.profil-eleve', compact('eleve', 'statistiques'));
        }

        return view('teacher.profil-eleve', compact('eleve', 'statistiques'));
    }

    /**
     * Valider les doublons de notes pour éviter les répétitions
     * 
     * @param array $notes Les notes à valider
     * @param bool $isPrimaire Si la classe est au niveau primaire
     * @return true|string Retourne true si valide, sinon message d'erreur
     */
    private function validerDoublonsNotes($notes, $isPrimaire, $periode = 'trimestre1')
    {
        // Vérifier chaque note individuellement sans regroupement
        foreach ($notes as $noteData) {
            // Ignorer les lignes vides
            if (empty($noteData['matiere_id']) || empty($noteData['eleve_id'])) {
                continue;
            }
            
            // Ignorer si aucune note n'est saisie
            $hasNoteCours = isset($noteData['note_cours']) && $noteData['note_cours'] !== null && $noteData['note_cours'] !== '';
            $hasNoteComposition = isset($noteData['note_composition']) && $noteData['note_composition'] !== null && $noteData['note_composition'] !== '';
            
            if (!$hasNoteCours && !$hasNoteComposition) {
                continue;
            }
            
            $eleve = \App\Models\Eleve::find($noteData['eleve_id']);
            $matiere = \App\Models\Matiere::find($noteData['matiere_id']);
            
            if (!$eleve || !$matiere) {
                continue;
            }
            
            // Vérifier les notes existantes dans la base de données
            $notesExistantes = \App\Models\Note::where('eleve_id', $noteData['eleve_id'])
                ->where('matiere_id', $noteData['matiere_id'])
                ->where('periode', $periode)
                ->get();
            
            // Log de débogage
            \Log::info('Vérification doublons Teacher - Élève: ' . $noteData['eleve_id'] . 
                      ' - Matière: ' . $noteData['matiere_id'] . 
                      ' - Période: ' . $periode . 
                      ' - Notes existantes: ' . $notesExistantes->count());
            
            // Si l'élève a déjà des notes dans cette matière pour cette période, bloquer
            if ($notesExistantes->isNotEmpty()) {
                \Log::info('Doublon détecté pour élève ' . $noteData['eleve_id'] . ' matière ' . $noteData['matiere_id']);
                return "les notes de cette matier a été déjà enregistrée rendez vous a la direction pour une modification";
            }
        }
        
        return true;
    }
}