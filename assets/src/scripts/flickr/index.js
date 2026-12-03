(function () {
    const config = window.ptFlickrConfig;

    if (!config || !config.endpoint || !config.nonce || !config.postId) {
        return;
    }

    document.querySelectorAll('.pt_flickr__figure[data-pt-flickr-attributes]').forEach(figure => {
        const button = document.createElement('button');
        button.type = 'button';
        button.className = 'pt_flickr__reload';
        button.textContent = 'Reload image';
        button.setAttribute('aria-label', 'Reload image and replace shortcode with an image block');
        figure.appendChild(button);

        button.addEventListener('click', async event => {
            event.preventDefault();
            button.disabled = true;

            try {
                const attributes = JSON.parse(figure.dataset.ptFlickrAttributes);
                const response = await fetch(config.endpoint, {
                    method: 'POST',
                    headers: {
                        'Content-Type': 'application/json',
                        'X-WP-Nonce': config.nonce,
                    },
                    body: JSON.stringify({
                        post_id: config.postId,
                        attributes,
                    }),
                });
                const result = await response.json();

                if (!response.ok) {
                    throw new Error(result.message || 'The image could not be reloaded.');
                }

                const template = document.createElement('template');
                template.innerHTML = result.html;
                const replacement = template.content.firstElementChild;

                if (!replacement) {
                    throw new Error('The image was saved, but its updated display could not be loaded.');
                }

                figure.replaceWith(replacement);
            } catch (error) {
                let message = figure.querySelector('[role="alert"]');

                if (!message) {
                    message = document.createElement('span');
                    message.setAttribute('role', 'alert');
                    figure.appendChild(message);
                }

                message.textContent = error.message;
                button.disabled = false;
            }
        });
    });
})();
