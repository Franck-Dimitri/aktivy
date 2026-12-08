import { describe, expect, it } from 'vitest';
import { onDate, type WeekTarget } from './week-target-card';

// Semaine du lundi 2 au dimanche 8 novembre 2026, repos le lundi
const week: WeekTarget = {
    target: 5000,
    actual: 3000,
    day: 3,
    days_left: 4,
    week_end: '2026-11-08',
    leading_rest: 1,
};

/**
 * Carte de l'objectif de la semaine : hors ligne, l'accueil gardé en mémoire peut dater de la veille,
 * la position dans la semaine est donc recalculée avec la date du téléphone.
 */
describe('onDate', () => {
    it('suit les jours de la semaine en cours', () => {
        expect(onDate(week, '2026-11-04')).toMatchObject({
            day: 3,
            days_left: 4,
            catch_up: false,
            catch_up_days: 1,
        });
        expect(onDate(week, '2026-11-08')).toMatchObject({
            day: 7,
            days_left: 0,
        });
    });

    it('ouvert dimanche, montre lundi le rattrapage du jour de repos', () => {
        expect(onDate(week, '2026-11-09')).toMatchObject({
            catch_up: true,
            rest_day: true,
            days_left: 0,
        });
    });

    it('avec lundi et mardi de repos, le rattrapage dure deux jours', () => {
        const twoDays = { ...week, leading_rest: 2 };

        expect(onDate(twoDays, '2026-11-09')).toMatchObject({
            catch_up: true,
            days_left: 1,
        });
        expect(onDate(twoDays, '2026-11-10')).toMatchObject({
            catch_up: true,
            days_left: 0,
        });
    });

    it("ne montre plus une semaine finie quand la nouvelle n'est pas encore chargée", () => {
        expect(onDate(week, '2026-11-10')).toBeNull();
        expect(onDate({ ...week, leading_rest: 0 }, '2026-11-09')).toBeNull();
    });
});
