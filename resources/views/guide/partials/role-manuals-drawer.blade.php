@if (!empty($portalRoleManuals))
    @include('guide.partials.role-manual-styles')

    @php
        $drawerDefaultRole = $portalDefaultManualRole ?? array_key_first($portalRoleManuals);
        $drawerSwitcher = $portalRoleSwitcher ?? [];
    @endphp

    <div
        id="roleManualsDrawer"
        class="rm-drawer-backdrop d-none rm-scope"
        role="dialog"
        aria-modal="true"
        aria-labelledby="roleManualsDrawerTitle"
        data-default-role="{{ $drawerDefaultRole }}"
    >
        <div class="rm-drawer-panel">
            <div class="rm-drawer-header">
                <div class="d-flex align-items-center gap-2">
                    <i class="bx bx-help-circle" style="font-size: 20px; color: #e5b8a8;"></i>
                    <div>
                        <h2 id="roleManualsDrawerTitle" class="mb-0" style="font-size: 16px; font-weight: 700; color: #f8efe6;">
                            Laleen Role Manuals
                        </h2>
                        <div style="font-size: 11.5px; color: #b8a29a;">
                            Daily routines, CRM workflows, and live KPI targets across all 10 roles.
                        </div>
                    </div>
                </div>

                <button type="button" class="rm-drawer-close" data-close-manuals-drawer aria-label="Close Role Manuals">
                    &times;
                </button>
            </div>

            @php
                $drawerDefaultMeta = collect($drawerSwitcher)->firstWhere('key', $drawerDefaultRole);
                $drawerDefaultDisplay = ($drawerDefaultMeta['label'] ?? 'Role Manual')
                    . (!empty($drawerDefaultMeta['is_own']) ? ' (Your Role)' : '');
            @endphp

            <div class="rm-drawer-body">
                <div class="rm-drawer-toolbar">
                    <div class="rm-role-dropdown" data-drawer-role-dropdown>
                        <button
                            type="button"
                            class="rm-role-trigger"
                            data-drawer-role-select
                            aria-haspopup="listbox"
                            aria-expanded="false"
                            aria-label="Select Role Manual"
                        >
                            <span class="rm-role-trigger-text" data-drawer-role-label>{{ $drawerDefaultDisplay }}</span>
                            <i class="bx bx-chevron-down rm-role-chevron" aria-hidden="true"></i>
                        </button>

                        <div class="rm-role-menu d-none" role="listbox" data-drawer-role-menu aria-label="Role Manuals">
                            @foreach ($drawerSwitcher as $item)
                                @php
                                    $itemDisplay = $item['label'] . (!empty($item['is_own']) ? ' (Your Role)' : '');
                                @endphp
                                <button
                                    type="button"
                                    class="rm-role-option {{ $item['key'] === $drawerDefaultRole ? 'is-selected' : '' }}"
                                    role="option"
                                    aria-selected="{{ $item['key'] === $drawerDefaultRole ? 'true' : 'false' }}"
                                    data-drawer-role-option="{{ $item['key'] }}"
                                    data-role-display="{{ $itemDisplay }}"
                                >
                                    <span class="rm-role-option-label">
                                        <span>{{ $item['label'] }}</span>
                                        @if (!empty($item['is_own']))
                                            <span class="rm-role-own-meta">(Your Role)</span>
                                        @endif
                                    </span>
                                    <i class="bx bx-check rm-role-option-check" aria-hidden="true"></i>
                                </button>
                            @endforeach
                        </div>
                    </div>

                    <button type="button" class="rm-my-role-link d-none" data-drawer-my-role>
                        My Role
                    </button>
                </div>

                @foreach ($portalRoleManuals as $rKey => $manual)
                    <div
                        class="{{ $rKey === $drawerDefaultRole ? '' : 'd-none' }}"
                        data-drawer-role-panel="{{ $rKey }}"
                    >
                        @include('guide.partials.role-manual-body', ['manual' => $manual])
                    </div>
                @endforeach
            </div>
        </div>
    </div>

    <script>
        (function () {
            const drawer = document.getElementById('roleManualsDrawer');
            if (!drawer) return;

            const openBtns = Array.from(document.querySelectorAll('[data-open-manuals-drawer]'));
            const closeBtns = Array.from(drawer.querySelectorAll('[data-close-manuals-drawer]'));
            const roleDropdown = drawer.querySelector('[data-drawer-role-dropdown]');
            const roleTrigger = drawer.querySelector('[data-drawer-role-select]');
            const roleLabel = drawer.querySelector('[data-drawer-role-label]');
            const roleMenu = drawer.querySelector('[data-drawer-role-menu]');
            const roleOptions = Array.from(drawer.querySelectorAll('[data-drawer-role-option]'));
            const myRoleBtn = drawer.querySelector('[data-drawer-my-role]');
            const rolePanels = Array.from(drawer.querySelectorAll('[data-drawer-role-panel]'));
            const defaultRole = drawer.getAttribute('data-default-role') || '';

            function setDrawerMenuOpen(open) {
                if (!roleDropdown || !roleTrigger || !roleMenu) return;
                roleDropdown.classList.toggle('is-open', open);
                roleMenu.classList.toggle('d-none', !open);
                roleTrigger.setAttribute('aria-expanded', open ? 'true' : 'false');
            }

            function selectDrawerRole(roleKey) {
                roleOptions.forEach(opt => {
                    const isSelected = opt.getAttribute('data-drawer-role-option') === roleKey;
                    opt.classList.toggle('is-selected', isSelected);
                    opt.setAttribute('aria-selected', isSelected ? 'true' : 'false');
                    if (isSelected && roleLabel) {
                        roleLabel.textContent = opt.getAttribute('data-role-display') || '';
                    }
                });
                if (myRoleBtn) {
                    myRoleBtn.classList.toggle('d-none', !defaultRole || roleKey === defaultRole);
                }
                rolePanels.forEach(panel => {
                    panel.classList.toggle('d-none', panel.getAttribute('data-drawer-role-panel') !== roleKey);
                });
                setDrawerMenuOpen(false);
                const body = drawer.querySelector('.rm-drawer-body');
                if (body) body.scrollTop = 0;
            }

            function openDrawer() {
                drawer.classList.remove('d-none');
                document.body.style.overflow = 'hidden';
            }

            function closeDrawer() {
                setDrawerMenuOpen(false);
                drawer.classList.add('d-none');
                document.body.style.overflow = '';
            }

            openBtns.forEach(btn => {
                btn.addEventListener('click', function () {
                    const targetRole = this.getAttribute('data-open-manuals-drawer') || defaultRole;
                    if (targetRole) selectDrawerRole(targetRole);
                    openDrawer();
                });
            });

            closeBtns.forEach(btn => btn.addEventListener('click', closeDrawer));

            drawer.addEventListener('click', function (e) {
                if (e.target === drawer) {
                    closeDrawer();
                    return;
                }
                if (roleDropdown && !roleDropdown.contains(e.target)) {
                    setDrawerMenuOpen(false);
                }
            });

            document.addEventListener('keydown', function (e) {
                if (e.key === 'Escape' && !drawer.classList.contains('d-none')) {
                    if (roleMenu && !roleMenu.classList.contains('d-none')) {
                        setDrawerMenuOpen(false);
                        if (roleTrigger) roleTrigger.focus();
                    } else {
                        closeDrawer();
                    }
                }
            });

            if (roleTrigger && roleMenu) {
                roleTrigger.addEventListener('click', function (e) {
                    e.stopPropagation();
                    setDrawerMenuOpen(roleMenu.classList.contains('d-none'));
                });
            }

            roleOptions.forEach(opt => {
                opt.addEventListener('click', function () {
                    const key = this.getAttribute('data-drawer-role-option');
                    if (key) selectDrawerRole(key);
                });
            });

            if (myRoleBtn) {
                myRoleBtn.addEventListener('click', function () {
                    if (defaultRole) selectDrawerRole(defaultRole);
                });
            }
        })();
    </script>
@endif
