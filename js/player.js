/**
 * @file
 * SCORM run-time API without persistence.
 *
 * Courses look for window.API (SCORM 1.2) or window.API_1484_11 (SCORM 2004)
 * in their parent windows and often refuse to start without it. This version
 * keeps values in memory until the page is closed or another part is opened.
 * Nothing is sent to the server. To store results later, send `values` to
 * Drupal in commit().
 */

((window, document) => {
  const version = document.documentElement.dataset.scormVersion;

  const defaults12 = {
    'cmi.core._children':
      'student_id,student_name,lesson_location,credit,lesson_status,entry,score,total_time,lesson_mode,exit,session_time',
    'cmi.core.score._children': 'raw,min,max',
    'cmi.core.student_id': '0',
    'cmi.core.student_name': '',
    'cmi.core.lesson_location': '',
    'cmi.core.credit': 'no-credit',
    'cmi.core.lesson_status': 'not attempted',
    'cmi.core.entry': 'ab-initio',
    'cmi.core.total_time': '0000:00:00.00',
    'cmi.core.lesson_mode': 'normal',
    'cmi.suspend_data': '',
    'cmi.launch_data': '',
  };

  const defaults2004 = {
    'cmi._version': '1.0',
    'cmi.learner_id': '0',
    'cmi.learner_name': '',
    'cmi.location': '',
    'cmi.credit': 'no-credit',
    'cmi.completion_status': 'unknown',
    'cmi.success_status': 'unknown',
    'cmi.entry': 'ab-initio',
    'cmi.total_time': 'PT0H0M0S',
    'cmi.mode': 'normal',
    'cmi.suspend_data': '',
    'cmi.launch_data': '',
    'cmi.score._children': 'scaled,raw,min,max',
  };

  /**
   * Creates the functions both SCORM versions share.
   *
   * @param {object} defaults
   *   The values a course can read before it has set anything.
   *
   * @return {object}
   *   The functions of the API, without version specific names.
   */
  function createRuntime(defaults) {
    let values = new Map(Object.entries(defaults));

    return {
      initialize() {
        values = new Map(Object.entries(defaults));
        return 'true';
      },
      getValue(name) {
        const key = String(name);
        if (values.has(key)) {
          return values.get(key);
        }
        if (key.endsWith('._count')) {
          // Lists such as cmi.interactions.0.id: highest index plus one.
          const prefix = key.slice(0, -'_count'.length);
          let count = 0;
          values.forEach((value, existing) => {
            if (existing.startsWith(prefix)) {
              const index = parseInt(existing.slice(prefix.length), 10);
              if (index >= count) {
                count = index + 1;
              }
            }
          });
          return String(count);
        }
        return '';
      },
      setValue(name, value) {
        values.set(String(name), String(value));
        return 'true';
      },
      commit() {
        return 'true';
      },
      finish() {
        return 'true';
      },
      getLastError() {
        return '0';
      },
      getErrorString() {
        return 'No error';
      },
      getDiagnostic() {
        return '';
      },
    };
  }

  // Offer only the API that fits the package, because many courses use the
  // first one they find. Offer both if the manifest does not name a version.
  if (version !== '2004') {
    const runtime = createRuntime(defaults12);
    window.API = {
      LMSInitialize: runtime.initialize,
      LMSGetValue: runtime.getValue,
      LMSSetValue: runtime.setValue,
      LMSCommit: runtime.commit,
      LMSFinish: runtime.finish,
      LMSGetLastError: runtime.getLastError,
      LMSGetErrorString: runtime.getErrorString,
      LMSGetDiagnostic: runtime.getDiagnostic,
    };
  }
  if (version !== '1.2') {
    const runtime = createRuntime(defaults2004);
    window.API_1484_11 = {
      Initialize: runtime.initialize,
      GetValue: runtime.getValue,
      SetValue: runtime.setValue,
      Commit: runtime.commit,
      Terminate: runtime.finish,
      GetLastError: runtime.getLastError,
      GetErrorString: runtime.getErrorString,
      GetDiagnostic: runtime.getDiagnostic,
    };
  }

  // The links work without JavaScript, this only marks the open part.
  document.addEventListener('click', (event) => {
    const link = event.target.closest('.scorm-nav a');
    if (link) {
      document
        .querySelectorAll('.scorm-nav a[aria-current]')
        .forEach((current) => current.removeAttribute('aria-current'));
      link.setAttribute('aria-current', 'true');
    }
  });
})(window, document);
