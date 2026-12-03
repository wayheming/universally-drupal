((Drupal, drupalSettings, once) => {
  Drupal.behaviors.universallyDrupal = {
    /**
     * Finish device authorization in the Drupal tab without exposing OAuth tokens.
     *
     * @param {Document|Element} context
     *   The document or fragment Drupal is attaching behaviors to.
     */
    attach(context) {
      const settings = drupalSettings.universallyDrupal;
      if (!settings) return;
      once(
        'universally-drupal-poll',
        '[data-universally-pending]',
        context,
      ).forEach((panel) => {
        let retries = 0;
        const status = document.createElement('p');
        status.setAttribute('role', 'status');
        panel.append(status);

        /**
         * Poll through Drupal's session-protected route at the requested interval.
         *
         * @param {string} csrf
         *   The current Drupal session token.
         */
        async function poll(csrf) {
          try {
            const response = await fetch(settings.pollUrl, {
              method: 'POST',
              credentials: 'same-origin',
              headers: { 'X-CSRF-Token': csrf },
            });
            if (!response.ok) throw new Error('Status unavailable');
            const result = await response.json();
            retries = 0;
            if (result.status === 'connected') {
              window.location.reload();
            } else if (result.status === 'pending') {
              setTimeout(() => poll(csrf), result.retry_after * 1000);
            } else {
              panel.querySelector('a')?.remove();
              status.textContent =
                result.status === 'denied'
                  ? Drupal.t(
                      'The connection request was denied. Reload this page to start again.',
                    )
                  : Drupal.t(
                      'This connection has ended. Reload this page to start again.',
                    );
            }
          } catch {
            retries += 1;
            if (retries < 3) setTimeout(() => poll(csrf), retries * 5000);
            else
              status.textContent = Drupal.t(
                'Automatic updates are unavailable. Use Check connection.',
              );
          }
        }

        fetch(settings.tokenUrl, { credentials: 'same-origin' })
          .then((response) => {
            if (!response.ok) throw new Error('Session token unavailable');
            return response.text();
          })
          .then((csrf) => setTimeout(poll, settings.pollAfter * 1000, csrf))
          .catch(() => {
            status.textContent = Drupal.t(
              'Use Check connection after approving in Universally.',
            );
          });
      });
    },
  };
})(Drupal, drupalSettings, once);
