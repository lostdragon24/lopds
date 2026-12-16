// ============================================
// Общие хелперы админ-панели
// ============================================
(function () {
    'use strict';

    // Безопасное экранирование HTML (в т.ч. кавычек — для значений атрибутов)
    window.escapeHtml = function (str) {
        const div = document.createElement('div');
        div.textContent = (str == null) ? '' : str;
        return div.innerHTML
            .replace(/"/g, '&quot;')
            .replace(/'/g, '&#39;');
    };

    // Форматирование размера файла
    window.formatBytes = function (bytes) {
        bytes = parseInt(bytes, 10) || 0;
        if (bytes <= 0) return '0 B';
        const units = ['B', 'KB', 'MB', 'GB'];
        let i = 0;
        while (bytes >= 1024 && i < units.length - 1) { bytes /= 1024; i++; }
        return bytes.toFixed(1) + ' ' + units[i];
    };

    // Показать/скрыть элемент по id
    window.toggleElement = function (id) {
        const el = document.getElementById(id);
        if (el) {
            el.style.display = el.style.display === 'none' ? 'block' : 'none';
        }
    };

    // Смена языка
    window.changeLanguage = function (lang) {
        if (typeof showAdminMessage === 'function') {
            showAdminMessage((window.ADMIN_LANG_CHANGING || 'Changing language...'), 'info');
        }

        const form = document.createElement('form');
        form.method = 'POST';
        form.action = (window.BASE_PATH || '') + '/change-language.php';
        form.style.display = 'none';

        const input = document.createElement('input');
        input.type = 'hidden';
        input.name = 'lang';
        input.value = lang;

        form.appendChild(input);

        // Явно указываем область сессии: change-language.php лежит в корне
        // и сам не может отличить админку от сайта только по своему пути.
        const scope = document.createElement('input');
        scope.type = 'hidden';
        scope.name = 'scope';
        scope.value = 'admin';
        form.appendChild(scope);

        document.body.appendChild(form);
        form.submit();
    };

    // Уведомления в админке
    window.showAdminMessage = function (message, type = 'info') {
        let container = document.getElementById('admin-notification-container');
        if (!container) {
            container = document.createElement('div');
            container.id = 'admin-notification-container';
            container.style.cssText = `
                position: fixed;
                top: 20px;
                right: 20px;
                z-index: 9999;
                max-width: 400px;
            `;
            document.body.appendChild(container);
        }

        const alertDiv = document.createElement('div');
        alertDiv.className = `alert alert-${type} alert-dismissible fade show`;
        alertDiv.style.cssText = `
            animation: slideInRight 0.3s ease;
            box-shadow: 0 4px 12px rgba(0,0,0,0.15);
            margin-bottom: 10px;
        `;

        let icon = 'fa-info-circle';
        if (type === 'success') icon = 'fa-check-circle';
        if (type === 'danger') icon = 'fa-exclamation-circle';
        if (type === 'warning') icon = 'fa-exclamation-triangle';

        alertDiv.innerHTML = `
            <div class="d-flex align-items-center">
                <i class="fas ${icon} me-2 fa-lg"></i>
                <div class="flex-grow-1">${message}</div>
                <button type="button" class="btn-close ms-2" data-bs-dismiss="alert" aria-label="Close"></button>
            </div>
        `;

        container.appendChild(alertDiv);

        setTimeout(() => {
            if (alertDiv && alertDiv.parentNode) {
                alertDiv.classList.remove('show');
                setTimeout(() => {
                    if (alertDiv.parentNode) alertDiv.remove();
                }, 300);
            }
        }, 5000);

        const closeBtn = alertDiv.querySelector('.btn-close');
        if (closeBtn) {
            closeBtn.addEventListener('click', () => {
                alertDiv.classList.remove('show');
                setTimeout(() => alertDiv.remove(), 300);
            });
        }
    };

    // Псевдоним-обёртка уведомлений для страниц, использующих showNotification
    window.showNotification = function (message, type = 'info') {
        if (typeof showAdminMessage === 'function') {
            showAdminMessage(message, type);
            return;
        }
        alert(message);
    };

    // Инициализация обработчиков
    document.addEventListener('DOMContentLoaded', function () {
        var tooltipTriggerList = [].slice.call(document.querySelectorAll('[data-bs-toggle="tooltip"]'));
        tooltipTriggerList.map(function (tooltipTriggerEl) {
            return new bootstrap.Tooltip(tooltipTriggerEl);
        });

        var popoverTriggerList = [].slice.call(document.querySelectorAll('[data-bs-toggle="popover"]'));
        popoverTriggerList.map(function (popoverTriggerEl) {
            return new bootstrap.Popover(popoverTriggerEl);
        });

        const langItems = document.querySelectorAll('.dropdown-item[data-lang]');
        langItems.forEach(item => {
            item.addEventListener('click', function (e) {
                e.preventDefault();
                const lang = this.getAttribute('data-lang');
                changeLanguage(lang);
            });
        });
    });
})();
