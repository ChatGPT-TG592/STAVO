(function () {
  const countrySelect = document.getElementById('school_country');
  const timezoneSelect = document.getElementById('school_timezone');
  const regionSelect = document.getElementById('school_region');

  const defaultsByCountry = {
    DE: 'Europe/Berlin',
    AT: 'Europe/Vienna',
    FR: 'Europe/Paris',
    LU: 'Europe/Luxembourg',
    US: 'America/New_York',
    GB: 'Europe/London',
    PL: 'Europe/Warsaw'
  };

  if (countrySelect && timezoneSelect) {
    const browserTimezone = Intl.DateTimeFormat().resolvedOptions().timeZone;
    if (browserTimezone && !timezoneSelect.dataset.userSelected) {
      const matchingOption = Array.from(timezoneSelect.options).find((option) => option.value === browserTimezone);
      if (matchingOption) timezoneSelect.value = browserTimezone;
    }
    const regionData = countrySelect.dataset.regionOptions
      ? JSON.parse(countrySelect.dataset.regionOptions)
      : null;
    countrySelect.addEventListener('change', () => {
      const selectedTimezone = defaultsByCountry[countrySelect.value];
      if (selectedTimezone) timezoneSelect.value = selectedTimezone;
      if (regionSelect && regionData) {
        const regions = regionData.regions[countrySelect.value] || {};
        const previousRegion = regionSelect.value;
        const options = [new Option('Bitte auswählen', '')];
        Object.entries(regions).forEach(([value, label]) => {
          options.push(new Option(label, value));
        });
        regionSelect.replaceChildren(...options);
        if (Object.prototype.hasOwnProperty.call(regions, previousRegion)) {
          regionSelect.value = previousRegion;
        }
        const regionLabel = document.querySelector('label[for="school_region"]');
        if (regionLabel) {
          regionLabel.textContent = regionData.labels[countrySelect.value] || 'Region der Schule';
        }
      }
    });
  }

  const locale = document.documentElement.dataset.locale || navigator.language || 'de-DE';
  const timezone = document.documentElement.dataset.timezone || Intl.DateTimeFormat().resolvedOptions().timeZone;
  const nowElements = Array.from(document.querySelectorAll('[data-stavo-live-clock], [data-stavo-live-date]'));
  if (nowElements.length === 0) return;

  function tick() {
    const now = new Date();
    nowElements.forEach((element) => {
      if (element.hasAttribute('data-stavo-live-clock')) {
        element.textContent = new Intl.DateTimeFormat(locale, {
          timeZone: timezone,
          hour: '2-digit',
          minute: '2-digit',
          second: '2-digit',
          hour12: false
        }).format(now);
      }
      if (element.hasAttribute('data-stavo-live-date')) {
        element.textContent = new Intl.DateTimeFormat(locale, {
          timeZone: timezone,
          weekday: 'long',
          day: '2-digit',
          month: '2-digit',
          year: 'numeric'
        }).format(now);
      }
    });
  }

  tick();
  window.setInterval(tick, 1000);
})();
