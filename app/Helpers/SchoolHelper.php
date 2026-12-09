<?php

namespace App\Helpers;

use App\Models\Etablissement;
use App\Models\AnneeScolaire;
use Illuminate\Support\Facades\Cache;

class SchoolHelper
{
    /**
     * Obtenir les informations de l'établissement
     */
    public static function getSchoolInfo()
    {
        return Cache::remember('school_info', 3600, function () {
            return Etablissement::principal();
        });
    }

    /**
     * Obtenir l'année scolaire active
     */
    public static function getActiveSchoolYear()
    {
        return Cache::remember('active_school_year', 3600, function () {
            return AnneeScolaire::anneeActive();
        });
    }

    /**
     * Obtenir toutes les informations pour les documents
     */
    public static function getDocumentInfo()
    {
        $school = self::getSchoolInfo();
        $year = self::getActiveSchoolYear();

        return [
            'school' => $school,
            'year' => $year,
            'logo_url' => $school && $school->logo ? asset('storage/' . $school->logo) : null,
            'cachet_url' => $school && $school->cachet ? asset('storage/' . $school->cachet) : null,
            'school_name' => $school ? $school->nom : 'École',
            'school_address' => $school ? $school->adresse : '',
            'school_phone' => $school ? $school->telephone : '',
            'school_email' => $school ? $school->email : '',
            'school_slogan' => $school ? $school->slogan : '',
            'school_description' => $school ? $school->description : '',
            'dg' => $school ? $school->dg : '',
            'dg_name' => $school ? $school->dg : '',
            'directeur_primaire' => $school ? $school->directeur_primaire : '',
            'prefixe_matricule' => $school ? $school->prefixe_matricule : '',
            'suffixe_matricule' => $school ? $school->suffixe_matricule : '',
            'statut_etablissement' => $school ? $school->statut_etablissement : '',
            'year_name' => $year ? $year->nom : '',
            'year_period' => $year ? $year->date_debut->format('d/m/Y') . ' - ' . $year->date_fin->format('d/m/Y') : '',
        ];
    }

    /**
     * Initiales du filigrane de carte, dérivées du nom de l'école (pas du préfixe matricule).
     */
    public static function filigraneCarte(?string $nom): string
    {
        $nom = trim((string) $nom);
        if ($nom === '') {
            return 'CS';
        }

        $normalized = mb_strtoupper($nom, 'UTF-8');
        $normalized = strtr($normalized, [
            'À' => 'A', 'Á' => 'A', 'Â' => 'A', 'Ä' => 'A', 'Ã' => 'A',
            'È' => 'E', 'É' => 'E', 'Ê' => 'E', 'Ë' => 'E',
            'Ì' => 'I', 'Í' => 'I', 'Î' => 'I', 'Ï' => 'I',
            'Ò' => 'O', 'Ó' => 'O', 'Ô' => 'O', 'Ö' => 'O',
            'Ù' => 'U', 'Ú' => 'U', 'Û' => 'U', 'Ü' => 'U',
            'Ç' => 'C', 'Ñ' => 'N', 'Œ' => 'OE', 'Æ' => 'AE',
            '’' => "'", '`' => "'",
        ]);

        $skip = ['DE', 'DU', 'DES', 'LA', 'LE', 'LES', 'ET', 'L', 'D', 'AU', 'AUX', 'EN'];
        $parts = preg_split("/[\s\-']+/u", $normalized) ?: [];
        $letters = '';

        foreach ($parts as $word) {
            $word = preg_replace('/[^A-Z0-9]/', '', (string) $word) ?? '';
            if ($word === '' || in_array($word, $skip, true)) {
                continue;
            }
            $letters .= mb_substr($word, 0, 1);
            if (mb_strlen($letters) >= 4) {
                break;
            }
        }

        if (mb_strlen($letters) >= 2) {
            return $letters;
        }

        $compact = preg_replace('/[^A-Z0-9]/', '', $normalized) ?? '';

        return mb_substr($compact, 0, 3) ?: 'CS';
    }

    /**
     * Vider le cache des informations de l'école
     */
    public static function clearCache()
    {
        Cache::forget('school_info');
        Cache::forget('active_school_year');
    }

    /**
     * Générer le prochain matricule
     */
    public static function generateMatricule()
    {
        $school = self::getSchoolInfo();
        
        if (!$school) {
            return date('Y') . str_pad(rand(1, 999), 3, '0', STR_PAD_LEFT);
        }
        
        $prefixe = $school->prefixe_matricule ?: date('Y');
        $suffixe = $school->suffixe_matricule ?: ''; // Pas de suffixe par défaut
        
        // Compter les élèves existants pour générer un numéro séquentiel
        $count = \App\Models\Eleve::count() + 1;
        
        // Générer un matricule unique
        do {
            $numero = str_pad($count, 3, '0', STR_PAD_LEFT);
            $matricule = $prefixe . $numero . $suffixe;
            $count++;
        } while (\App\Models\Eleve::where('numero_etudiant', $matricule)->exists());
        
        return $matricule;
    }

    /**
     * Obtenir l'en-tête pour les documents
     */
    public static function getDocumentHeader()
    {
        $info = self::getDocumentInfo();
        
        return [
            'title' => $info['school_name'],
            'subtitle' => $info['school_slogan'],
            'address' => $info['school_address'],
            'contact' => trim(($info['school_phone'] ? 'Tél: ' . $info['school_phone'] : '') . 
                         ($info['school_phone'] && $info['school_email'] ? ' | ' : '') . 
                         ($info['school_email'] ? 'Email: ' . $info['school_email'] : '')),
            'logo' => $info['logo_url'],
            'cachet' => $info['cachet_url'],
            'year' => $info['year_name'],
            'period' => $info['year_period'],
        ];
    }
}
