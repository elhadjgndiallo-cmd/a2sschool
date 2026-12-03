<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;

class TestMensuel extends Model
{
    use HasFactory;

    protected $fillable = [
        'eleve_id',
        'classe_id',
        'matiere_id',
        'enseignant_id',
        'mois',
        'annee',
        'note',
        'coefficient',
        'created_by'
    ];

    protected $casts = [
        'note' => 'decimal:2',
        'coefficient' => 'integer',
        'mois' => 'integer',
        'annee' => 'integer'
    ];

    /**
     * Relation avec l'élève
     */
    public function eleve()
    {
        return $this->belongsTo(Eleve::class);
    }

    /**
     * Relation avec la classe
     */
    public function classe()
    {
        return $this->belongsTo(Classe::class);
    }

    /**
     * Relation avec la matière
     */
    public function matiere()
    {
        return $this->belongsTo(Matiere::class);
    }

    /**
     * Relation avec l'enseignant
     */
    public function enseignant()
    {
        return $this->belongsTo(Enseignant::class);
    }

    /**
     * Relation avec l'utilisateur qui a créé le test
     */
    public function createdBy()
    {
        return $this->belongsTo(Utilisateur::class, 'created_by');
    }

    /**
     * Scope pour filtrer par mois et année
     */
    public function scopeParPeriode($query, $mois, $annee)
    {
        return $query->where('mois', $mois)->where('annee', $annee);
    }

    /**
     * Scope pour filtrer par classe
     */
    public function scopeParClasse($query, $classeId)
    {
        return $query->where('classe_id', $classeId);
    }

    /**
     * Scope pour filtrer par matière
     */
    public function scopeParMatiere($query, $matiereId)
    {
        return $query->where('matiere_id', $matiereId);
    }

    /**
     * Obtenir le nom du mois en français
     */
    public function getNomMoisAttribute()
    {
        $mois = [
            1 => 'Janvier', 2 => 'Février', 3 => 'Mars', 4 => 'Avril',
            5 => 'Mai', 6 => 'Juin', 7 => 'Juillet', 8 => 'Août',
            9 => 'Septembre', 10 => 'Octobre', 11 => 'Novembre', 12 => 'Décembre'
        ];
        
        return $mois[$this->mois] ?? 'Inconnu';
    }

    /**
     * Obtenir la période complète (mois année)
     */
    public function getPeriodeAttribute()
    {
        return $this->nom_mois . ' ' . $this->annee;
    }

    /**
     * Vérifier si un test mensuel existe déjà pour un élève, matière et période
     */
    public static function existeDeja($eleveId, $matiereId, $mois, $annee)
    {
        return static::where('eleve_id', $eleveId)
                    ->where('matiere_id', $matiereId)
                    ->where('mois', $mois)
                    ->where('annee', $annee)
                    ->exists();
    }

    /**
     * Obtenir les tests mensuels d'une classe pour une période donnée
     */
    public static function getTestsClasse($classeId, $mois, $annee)
    {
        return static::with(['eleve.utilisateur', 'matiere'])
                    ->parClasse($classeId)
                    ->parPeriode($mois, $annee)
                    ->orderBy('eleve_id')
                    ->orderBy('matiere_id')
                    ->get();
    }

    /**
     * Calculer la moyenne mensuelle d'un élève
     * Formule: Somme de (note × coefficient) / Somme des coefficients
     */
    public static function calculerMoyenneMensuelle($eleveId, $mois, $annee)
    {
        $tests = static::where('eleve_id', $eleveId)
                      ->parPeriode($mois, $annee)
                      ->get();

        if ($tests->isEmpty()) {
            return null;
        }

        $sommeNoteCoefficient = 0;
        $sommeCoefficients = 0;

        foreach ($tests as $test) {
            $sommeNoteCoefficient += $test->note * $test->coefficient;
            $sommeCoefficients += $test->coefficient;
        }

        return $sommeCoefficients > 0 ? round($sommeNoteCoefficient / $sommeCoefficients, 2) : 0;
    }

    /**
     * Mois civils d'une période de composition (oct–déc / jan–mars / avr–juin).
     *
     * @return array<int, array{mois: int, annee: int}>
     */
    public static function moisPourPeriode(string $periode, AnneeScolaire $annee): array
    {
        $anneeDebut = (int) optional($annee->date_debut)->year;
        if ($anneeDebut <= 0) {
            $anneeDebut = (int) date('Y');
        }
        $anneeFin = $anneeDebut + 1;

        return match ($periode) {
            'trimestre1', 'semestre1' => [
                ['mois' => 10, 'annee' => $anneeDebut],
                ['mois' => 11, 'annee' => $anneeDebut],
                ['mois' => 12, 'annee' => $anneeDebut],
            ],
            'trimestre2', 'semestre2' => [
                ['mois' => 1, 'annee' => $anneeFin],
                ['mois' => 2, 'annee' => $anneeFin],
                ['mois' => 3, 'annee' => $anneeFin],
            ],
            'trimestre3' => [
                ['mois' => 4, 'annee' => $anneeFin],
                ['mois' => 5, 'annee' => $anneeFin],
                ['mois' => 6, 'annee' => $anneeFin],
            ],
            default => [],
        };
    }

    /**
     * Tests mensuels d'un élève/matière pour une période (1 à 3 mois).
     *
     * @return \Illuminate\Support\Collection<int, self>
     */
    public static function notesPourNoteCours(int $eleveId, int $matiereId, string $periode, AnneeScolaire $annee)
    {
        $moisCibles = self::moisPourPeriode($periode, $annee);
        if ($moisCibles === []) {
            return collect();
        }

        return static::query()
            ->where('eleve_id', $eleveId)
            ->where('matiere_id', $matiereId)
            ->where(function ($q) use ($moisCibles) {
                foreach ($moisCibles as $cible) {
                    $q->orWhere(function ($q2) use ($cible) {
                        $q2->where('mois', $cible['mois'])->where('annee', $cible['annee']);
                    });
                }
            })
            ->orderBy('annee')
            ->orderBy('mois')
            ->get()
            ->take(-3)
            ->values();
    }

    /**
     * Moyenne simple des tests mensuels (3, 2 ou 1) pour préremplir note_cours.
     */
    public static function moyenneNoteCours(int $eleveId, int $matiereId, string $periode, AnneeScolaire $annee): ?float
    {
        $detail = self::detailMoyenneNoteCours($eleveId, $matiereId, $periode, $annee);

        return $detail['moyenne'];
    }

    /**
     * @return array{moyenne: float|null, notes: array<int, array{mois: int, annee: int, note: float, libelle: string}>, libelle: string|null}
     */
    public static function detailMoyenneNoteCours(int $eleveId, int $matiereId, string $periode, AnneeScolaire $annee): array
    {
        $tests = self::notesPourNoteCours($eleveId, $matiereId, $periode, $annee);
        if ($tests->isEmpty()) {
            return [
                'moyenne' => null,
                'notes' => [],
                'libelle' => null,
            ];
        }

        $notes = $tests->map(function (self $test) {
            return [
                'mois' => (int) $test->mois,
                'annee' => (int) $test->annee,
                'note' => round((float) $test->note, 2),
                'libelle' => $test->nom_mois,
            ];
        })->all();

        $moyenne = round((float) $tests->avg('note'), 2);
        $count = count($notes);
        $details = collect($notes)
            ->map(fn (array $n) => mb_strtolower(mb_substr($n['libelle'], 0, 3)) . '. ' . number_format($n['note'], 2, ',', ' '))
            ->implode(', ');

        $prefixe = $count === 1
            ? 'Note de ' . $notes[0]['libelle']
            : 'Moyenne de ' . $count . ' notes';

        return [
            'moyenne' => $moyenne,
            'notes' => $notes,
            'libelle' => $prefixe . ' (' . $details . ')',
        ];
    }

    /**
     * Carte JSON pour la saisie en masse : eleve_id → matiere_id → notes du mois.
     *
     * @return array<int, array<int, array<int, array{mois: int, annee: int, note: float}>>>
     */
    public static function carteNotesMensuellesPourClasse(int $classeId, AnneeScolaire $annee): array
    {
        $anneeDebut = (int) optional($annee->date_debut)->year;
        if ($anneeDebut <= 0) {
            return [];
        }
        $anneeFin = $anneeDebut + 1;

        $tests = static::query()
            ->where('classe_id', $classeId)
            ->where(function ($q) use ($anneeDebut, $anneeFin) {
                $q->where(function ($q2) use ($anneeDebut) {
                    $q2->where('annee', $anneeDebut)->whereIn('mois', [10, 11, 12]);
                })->orWhere(function ($q2) use ($anneeFin) {
                    $q2->where('annee', $anneeFin)->whereIn('mois', [1, 2, 3, 4, 5, 6]);
                });
            })
            ->get(['eleve_id', 'matiere_id', 'mois', 'annee', 'note']);

        $carte = [];
        foreach ($tests as $test) {
            $carte[(int) $test->eleve_id][(int) $test->matiere_id][] = [
                'mois' => (int) $test->mois,
                'annee' => (int) $test->annee,
                'note' => round((float) $test->note, 2),
            ];
        }

        return $carte;
    }
}
