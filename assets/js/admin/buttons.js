/* eslint n/no-unsupported-features/node-builtins: "off" */
/* globals photoboothTools shellCommand csrf */
$(function () {
    // Highlight save button on form changes
    const $saveButton = $('#save-admin-btn');
    const initialSerialized = $('form').serialize();

    $(document).on('change input', 'form :input', function () {
        const currentSerialized = $('form').serialize();

        if (currentSerialized !== initialSerialized) {
            $saveButton.addClass('isDirty');
        } else {
            $saveButton.removeClass('isDirty');
        }
    });

    $('#reset-btn').on('click', function (e) {
        e.preventDefault();
        const msg = photoboothTools.getTranslation('really_delete');
        const really = confirm(msg);
        const elem = $(this);
        elem.addClass('saving');
        if (really) {
            // show loader
            $('.pageLoader').addClass('isActive');
            $('.pageLoader').find('label').html(photoboothTools.getTranslation('saving'));

            const data = new FormData(document.querySelector('form'));
            data.append('type', 'reset');
            if (typeof csrf !== 'undefined') {
                data.append(csrf.key, csrf.token);
            }

            fetch('../api/admin.php', {
                method: 'POST',
                body: data
            })
                .then((response) => response.json())
                .then((data) => {
                    if (data.status === 'success') {
                        window.location.reload();
                    } else {
                        photoboothTools.console.logDev(data.message);
                        window.location.reload();
                    }
                })
                .catch((error) => {
                    photoboothTools.console.logDev('Error:', error);
                });
        } else {
            elem.removeClass('saving');
        }
    });

    // Booth (FSD FR-8c.35): a recipient of the admin mails that is not a valid
    // address (or upstream's example) is not saved; the setting is marked.
    const adminToInvalid = function () {
        const input = document.querySelector('[name="mail[admin_to]"]');
        if (!input) {
            return false;
        }
        const to = input.value.trim();
        const bad =
            to !== '' &&
            (to.length > 254 || to === 'photobooth@example.com' || !/^[^\s@]+@[^\s@.]+(\.[^\s@.]+)+$/.test(to));
        $('#mail\\:mail_admin_to').toggleClass('required', bad);
        if (bad) {
            input.scrollIntoView({ block: 'center' });
            input.focus();
        }
        return bad;
    };

    // Booth (FSD FR-8f.16, Appendix C): a Webseite of the FTP or WebDAV upload changed to anything but an
    // https:// address is not saved; the setting shows why (translation key website_https_required, de/en
    // approved 2026-12-18). An unchanged value is left alone.
    const websiteInvalid = function () {
        let first = null;
        ['ftp', 'webdav'].forEach((section) => {
            const input = document.querySelector('[name="' + section + '[website]"]');
            if (!input) {
                return;
            }
            const card = input.closest('.adminSettingCard');
            const value = input.value.trim();
            const bad = value !== '' && value !== input.defaultValue.trim() && !/^https:\/\/[^/\s]+/i.test(value);
            let note = card ? card.querySelector('.booth-website-refused') : null;
            if (bad && card && !note) {
                note = document.createElement('p');
                note.className = 'booth-website-refused mt-2 text-sm font-bold text-red-600';
                note.setAttribute('role', 'alert');
                note.textContent = photoboothTools.getTranslation('website_https_required');
                card.appendChild(note);
            }
            note?.classList.toggle('hidden', !bad);
            card?.classList.toggle('required', bad);
            if (bad && !first) {
                first = input;
            }
        });
        if (first) {
            first.scrollIntoView({ block: 'center' });
            first.focus();
        }
        return first !== null;
    };

    // Booth (FSD NFR-15.16): a WebDAV address that does not start with https:// is not saved; the
    // setting is marked and says why (Appendix C).
    const webdavUrlInvalid = function () {
        const input = document.querySelector('[name="webdav[url]"]');
        if (!input) {
            return false;
        }
        const url = input.value.trim();
        const bad = url !== '' && !/^https:\/\/[^/\s]+/i.test(url);
        const card = document.getElementById('webdav:url');
        $(card).toggleClass('required', bad);
        let note = card ? card.querySelector('.booth-webdav-https') : null;
        if (bad && card && !note) {
            note = document.createElement('p');
            note.className = 'booth-webdav-https mt-2 text-sm font-bold text-red-600';
            note.setAttribute('role', 'alert');
            note.textContent = photoboothTools.getTranslation('webdav:https_required');
            card.appendChild(note);
        }
        if (note) {
            note.classList.toggle('hidden', !bad);
        }
        if (bad) {
            input.scrollIntoView({ block: 'center' });
            input.focus();
        }
        return bad;
    };

    // Booth (FSD FR-12d.3): a staff PIN that is not 6 digits is not saved; the setting says why.
    const staffPinInvalid = function () {
        const input = document.querySelector('[name="login[staff_pin]"]');
        if (!input) {
            return false;
        }
        const card = input.closest('.adminSettingCard');
        const bad = input.value !== '' && !/^\d{6}$/.test(input.value);
        let note = card ? card.querySelector('.booth-staff-pin') : null;
        if (bad && card && !note) {
            note = document.createElement('p');
            note.className = 'booth-staff-pin mt-2 text-sm font-bold text-red-600';
            note.setAttribute('role', 'alert');
            note.textContent = photoboothTools.getTranslation('authentication:staff_pin_digits');
            card.appendChild(note);
        }
        note?.classList.toggle('hidden', !bad);
        card?.classList.toggle('required', bad);
        if (bad) {
            input.scrollIntoView({ block: 'center' });
            input.focus();
        }
        return bad;
    };

    $('#save-admin-btn').on('click', function (e) {
        e.preventDefault();
        if (adminToInvalid() || websiteInvalid() || webdavUrlInvalid() || staffPinInvalid()) {
            return;
        }

        // show loader
        $('.pageLoader').addClass('isActive');
        $('.pageLoader').find('label').html(photoboothTools.getTranslation('saving'));

        const data = new FormData(document.querySelector('form'));
        data.append('type', 'config');
        if (typeof csrf !== 'undefined') {
            data.append(csrf.key, csrf.token);
        }

        fetch('../api/admin.php', {
            method: 'POST',
            body: data
        })
            .then((response) => response.json())
            .then((data) => {
                if (data.status === 'success') {
                    window.location.reload();
                } else {
                    photoboothTools.console.logDev(data.message);
                    window.location.reload();
                }
            })
            .catch((error) => {
                photoboothTools.console.logDev('Error:', error);
            });
    });

    $('#screensaver-preview-btn').on('click', function (e) {
        e.preventDefault();
        window.open('../?screensaverPreview=1', '_blank');
        return false;
    });

    $('#layout-generator').on('click', function (ev) {
        ev.preventDefault();
        window.open('../admin/generator');

        return false;
    });

    // Test connection of the FTP and the WebDAV upload (booth FSD FR-8f.6),
    // with the values in the form.
    const testConnection = function (elem, url, section) {
        // show loader
        $('.pageLoader').addClass('isActive');
        $('.pageLoader').find('label').html(photoboothTools.getTranslation('checking'));
        $('[id^="' + section + ':"]').removeClass('required');

        $.ajax({
            url: url,
            dataType: 'json',
            data: (function () {
                const formData = $('form').serializeArray();
                if (typeof csrf !== 'undefined') {
                    formData.push({ name: csrf.key, value: csrf.token });
                }
                return formData;
            })(),
            type: 'post',
            success: (resp) => {
                photoboothTools.console.log('resp', resp);

                resp.missing.forEach((el) => {
                    photoboothTools.console.log(el);
                    $('#' + section + '\\:' + el).addClass('required');
                });
                alert(photoboothTools.getTranslation(resp.message));
            },

            error: (jqXHR) => {
                photoboothTools.console.log('Error checking ' + section + ' connection: ', jqXHR.responseText);
            },

            complete: (jqXHR, textStatus) => {
                const status = jqXHR.status;
                let classes = 'isActive isSuccess';
                let findClasses = '.success span';
                if (status != 200 || jqXHR.responseJSON?.response != 'success' || textStatus != 'success') {
                    classes = 'isActive isError';
                    findClasses = '.error span';
                }

                $('.pageLoader').removeClass('isActive');
                $('.adminToast').addClass(classes);
                const msg = elem.find(findClasses).html();
                $('.adminToast').find('.headline').html(msg);

                setTimeout(function () {
                    $('.adminToast').removeClass('isActive');
                }, 2000);
            }
        });
    };

    $('#test-connection').on('click', function (e) {
        e.preventDefault();
        testConnection($(this), '../api/testFtpConnection.php', 'ftp');
    });

    $('#test-webdav-connection').on('click', function (e) {
        e.preventDefault();
        testConnection($(this), '../api/testWebdavConnection.php', 'webdav');
    });

    $('#diskusage-btn').on('click', function (e) {
        e.preventDefault();
        location.assign('../admin/diskusage');

        return false;
    });

    $('#databaserebuild-btn').on('click', function (e) {
        e.preventDefault();
        const elem = $(this);

        // show loader
        $('.pageLoader').addClass('isActive');
        $('.pageLoader').find('label').html(photoboothTools.getTranslation('busy'));

        $.ajax({
            url: '../api/rebuildImageDB.php',
            data: { [csrf.key]: csrf.token },
            // eslint-disable-next-line no-unused-vars
            success: function (resp) {
                $('.pageLoader').removeClass('isActive');
                $('.adminToast').addClass('isActive isSuccess');
                const msg = elem.find('.success span').html();
                $('.adminToast').find('.headline').html(msg);

                setTimeout(function () {
                    $('.adminToast').removeClass('isActive');
                }, 3000);
            }
        });
    });

    $('#checkversion-btn').on('click', function (ev) {
        ev.preventDefault();
        const elem = $(this);

        // show loader
        $('.pageLoader').addClass('isActive');
        $('.pageLoader').find('label').html(photoboothTools.getTranslation('checking'));

        $.ajax({
            url: '../api/checkVersion.php',
            method: 'GET',
            data: { [csrf.key]: csrf.token },
            success: (data) => {
                $('#checkVersion').empty();
                photoboothTools.console.log('data', data);
                if (!data.updateAvailable) {
                    $('#current_version_text').text(photoboothTools.getTranslation('using_latest_version'));
                } else if (/^\d+\.\d+\.\d+$/u.test(data.availableVersion)) {
                    $('#current_version_text').text(photoboothTools.getTranslation('current_version'));
                    $('#current_version').text(data.currentVersion);
                    $('#available_version_text').text(photoboothTools.getTranslation('available_version'));
                    $('#available_version').text(data.availableVersion);
                } else {
                    $('#current_version_text').text(photoboothTools.getTranslation('test_update_available'));
                }

                $('.pageLoader').removeClass('isActive');
                $('.adminToast').addClass('isActive isSuccess');
                const msg = elem.find('.success span').html();
                $('.adminToast').find('.headline').html(msg);

                setTimeout(function () {
                    $('.adminToast').removeClass('isActive');
                }, 2000);
            },

            error: (jqXHR) => {
                photoboothTools.console.log('Error checking Version: ', jqXHR.responseText);

                $('.pageLoader').removeClass('isActive');
                $('.adminToast').addClass('isActive isError');
                const msg = elem.find('.error span').html();
                $('.adminToast').find('.headline').html(msg);

                setTimeout(function () {
                    $('.adminToast').removeClass('isActive');
                }, 2000);
            }
        });
    });

    $('#reset-print-lock-btn').on('click', function (e) {
        e.preventDefault();
        const elem = $(this);

        // show loader
        $('.pageLoader').addClass('isActive');
        $('.pageLoader').find('label').html(photoboothTools.getTranslation('busy'));

        $.ajax({
            method: 'GET',
            url: '../api/printDB.php',
            data: {
                action: 'unlockPrint',
                [csrf.key]: csrf.token
            },
            success: (data) => {
                $('.pageLoader').removeClass('isActive');
                if (data.success) {
                    $('.adminToast').addClass('isActive isSuccess');
                    const msg = elem.find('.success span').html();
                    $('.adminToast').find('.headline').html(msg);
                } else {
                    $('.adminToast').addClass('isActive isError');
                    const msg = elem.find('.error span').html();
                    $('.adminToast').find('.headline').html(msg);
                }
                setTimeout(function () {
                    $('.adminToast').removeClass('isActive');
                }, 2000);
            }
        });
    });

    $('#soundtest-btn').on('click', function (ev) {
        ev.preventDefault();

        let audioElement = document.getElementById('testaudio');
        if (audioElement === null) {
            audioElement = document.createElement('audio');
            audioElement.id = 'testaudio';
            document.body.append(audioElement);
        }

        let soundfile;
        if ($('[name="sound[voice]"]').val() === 'custom') {
            soundfile =
                '/private/sounds/' +
                $('[name="sound[voice]"]').val() +
                '/counter-' +
                Math.floor(Math.random() * 10 + 1) +
                '.mp3';
        } else {
            soundfile =
                '/resources/sounds/' +
                $('[name="sound[voice]"]').val() +
                '/' +
                $('[name="ui[language]"]').val() +
                '/counter-' +
                Math.floor(Math.random() * 10 + 1) +
                '.mp3';
        }
        audioElement.src = soundfile;
        audioElement.play().catch((error) => {
            photoboothTools.console.log('Error with audio.play: ' + error);
        });
        return false;
    });

    $('#debugpanel-btn').on('click', function (ev) {
        ev.preventDefault();
        window.open('../admin/debug');

        return false;
    });

    $('#translate-btn').on('click', function (ev) {
        ev.preventDefault();
        window.open('https://crowdin.com/project/photobooth');

        return false;
    });

    $('#filesupload-btn').on('click', function (ev) {
        ev.preventDefault();
        window.open('../admin/upload');

        return false;
    });

    $('#reboot-btn').on('click', function (ev) {
        ev.preventDefault();
        shellCommand('reboot');

        return false;
    });

    $('#shutdown-btn').on('click', function (ev) {
        ev.preventDefault();
        shellCommand('shutdown');

        return false;
    });
});
