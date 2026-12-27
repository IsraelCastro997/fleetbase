import LanguageService from '@fleetbase/ember-core/services/language';

const spanishLabels = {
    'es-mx': 'Español (México)',
    'es-es': 'Español (España)',
    'es-pa': 'Español (Panamá)',
};

export default class ConsoleLanguageService extends LanguageService {
    _findCountryDataForLocale(locale) {
        const country = super._findCountryDataForLocale(locale);
        const language = spanishLabels[locale];
        return country && language ? { ...country, language } : country;
    }
}
