@php
    $notesMensuellesCarte = $notesMensuellesCarte ?? [];
    $anneeDebutNotesMensuelles = $anneeDebutNotesMensuelles ?? null;
@endphp
@if(!empty($anneeDebutNotesMensuelles))
@push('scripts')
<script>
document.addEventListener('DOMContentLoaded', function () {
    const notesMensuellesCarte = @json($notesMensuellesCarte);
    const anneeDebutNotesMensuelles = {{ (int) $anneeDebutNotesMensuelles }};
    const anneeFinNotesMensuelles = anneeDebutNotesMensuelles + 1;
    const nomsMoisCourts = {
        1: 'janv.', 2: 'févr.', 3: 'mars', 4: 'avr.',
        5: 'mai', 6: 'juin', 7: 'juil.', 8: 'août',
        9: 'sept.', 10: 'oct.', 11: 'nov.', 12: 'déc.'
    };

    function moisPourPeriode(periode) {
        if (periode === 'trimestre1' || periode === 'semestre1') {
            return [
                { mois: 10, annee: anneeDebutNotesMensuelles },
                { mois: 11, annee: anneeDebutNotesMensuelles },
                { mois: 12, annee: anneeDebutNotesMensuelles }
            ];
        }
        if (periode === 'trimestre2' || periode === 'semestre2') {
            return [
                { mois: 1, annee: anneeFinNotesMensuelles },
                { mois: 2, annee: anneeFinNotesMensuelles },
                { mois: 3, annee: anneeFinNotesMensuelles }
            ];
        }
        if (periode === 'trimestre3') {
            return [
                { mois: 4, annee: anneeFinNotesMensuelles },
                { mois: 5, annee: anneeFinNotesMensuelles },
                { mois: 6, annee: anneeFinNotesMensuelles }
            ];
        }
        return [];
    }

    function notesEleveMatiere(eleveId, matiereId) {
        const parEleve = notesMensuellesCarte[eleveId] || notesMensuellesCarte[String(eleveId)] || {};
        return parEleve[matiereId] || parEleve[String(matiereId)] || [];
    }

    function moyenneDepuisMensuel(eleveId, matiereId, periode) {
        const cibles = moisPourPeriode(periode);
        if (!cibles.length || !eleveId || !matiereId) {
            return null;
        }

        const notes = notesEleveMatiere(eleveId, matiereId)
            .filter(function (n) {
                return cibles.some(function (cible) {
                    return Number(n.mois) === Number(cible.mois) && Number(n.annee) === Number(cible.annee);
                });
            })
            .sort(function (a, b) {
                return (a.annee - b.annee) || (a.mois - b.mois);
            })
            .slice(-3);

        if (!notes.length) {
            return null;
        }

        const somme = notes.reduce(function (acc, n) { return acc + parseFloat(n.note); }, 0);
        const moyenne = Math.round((somme / notes.length) * 100) / 100;
        const details = notes.map(function (n) {
            return (nomsMoisCourts[n.mois] || n.mois) + ' ' + Number(n.note).toFixed(2).replace('.', ',');
        }).join(', ');
        const prefixe = notes.length === 1
            ? 'Note de ' + (nomsMoisCourts[notes[0].mois] || notes[0].mois)
            : 'Moyenne de ' + notes.length + ' notes';

        return {
            moyenne: moyenne,
            libelle: prefixe + ' (' + details + ')'
        };
    }

    function peutEtreAutoRempli(input) {
        if (!input) {
            return false;
        }
        if (!input.value) {
            return true;
        }
        return input.dataset.auto !== '0';
    }

    function remplirNoteCoursLigne(row) {
        const input = row.querySelector('.note-cours-input');
        const matiereSelect = row.querySelector('.matiere-select');
        const periodeSelect = document.getElementById('periode');
        if (!input || !matiereSelect || !periodeSelect) {
            return;
        }

        if (!peutEtreAutoRempli(input)) {
            return;
        }

        const resultat = moyenneDepuisMensuel(
            row.dataset.eleveId,
            matiereSelect.value,
            periodeSelect.value
        );

        if (!resultat) {
            if (input.dataset.auto === '1') {
                input.value = '';
                input.removeAttribute('title');
                input.dispatchEvent(new Event('input', { bubbles: true }));
            }
            return;
        }

        input.value = resultat.moyenne.toFixed(2);
        input.dataset.auto = '1';
        input.title = resultat.libelle;
        input.dispatchEvent(new Event('input', { bubbles: true }));
    }

    function remplirToutesLesLignes() {
        document.querySelectorAll('tr[data-eleve-id]').forEach(remplirNoteCoursLigne);
    }

    document.addEventListener('input', function (e) {
        if (!e.target.classList.contains('note-cours-input') || !e.isTrusted) {
            return;
        }
        if (!e.target.value) {
            e.target.dataset.auto = '1';
            e.target.removeAttribute('title');
            return;
        }
        e.target.dataset.auto = '0';
        e.target.removeAttribute('title');
    });

    document.querySelectorAll('.matiere-select').forEach(function (select) {
        select.addEventListener('change', function () {
            const row = select.closest('tr[data-eleve-id]');
            if (row) {
                remplirNoteCoursLigne(row);
            }
        });
    });

    const periodeSelect = document.getElementById('periode');
    if (periodeSelect) {
        periodeSelect.addEventListener('change', remplirToutesLesLignes);
    }

    const appliquerTous = document.getElementById('appliquer-matiere-tous');
    if (appliquerTous) {
        appliquerTous.addEventListener('click', function () {
            setTimeout(remplirToutesLesLignes, 0);
        });
    }
});
</script>
@endpush
@endif
