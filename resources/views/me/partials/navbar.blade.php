<header class="rd-navbar">
    <button class="rd-sidebar__toggle" type="button" aria-label="Open navigation"
            aria-controls="rdSidebar" aria-expanded="false">
        <i class="ri-menu-line" aria-hidden="true"></i>
    </button>

    <div class="rd-navbar__context" aria-label="Current area">
        <i class="ri-user-3-line" aria-hidden="true"></i>
        <span>My account</span>
    </div>

    <div class="rd-navbar__spacer"></div>

    @if (auth()->user()?->is_admin || auth()->user()?->adminRoles()->exists())
        <a href="{{ route('admin.dashboard') }}" class="rd-btn rd-btn--ghost">
            <i class="ri-shield-keyhole-line" aria-hidden="true"></i> Admin console
        </a>
    @endif

    <button class="rd-icon-btn" type="button" data-theme-toggle
            aria-label="Switch theme" title="Switch theme">
        <i class="ri-sun-line" aria-hidden="true"></i>
    </button>

    <div class="dropdown">
        <button class="rd-btn rd-btn--ghost dropdown-toggle" type="button"
                data-bs-toggle="dropdown" aria-expanded="false"
                aria-label="Account menu for {{ auth()->user()?->username ?? 'account' }}">
            <i class="ri-account-circle-line" aria-hidden="true"></i>
            <span class="rd-user-label">{{ auth()->user()?->username ?? 'account' }}</span>
        </button>
        <ul class="dropdown-menu dropdown-menu-end">
            <li>
                <a class="dropdown-item" href="{{ route('me.index') }}">
                    <i class="ri-user-settings-line" aria-hidden="true"></i> Profile &amp; security
                </a>
            </li>
            <li><hr class="dropdown-divider"></li>
            <li>
                <form method="POST" action="{{ route('me.logout') }}" class="m-0">
                    @csrf
                    <button type="submit" class="dropdown-item rd-danger">
                        <i class="ri-logout-box-r-line" aria-hidden="true"></i> Sign out
                    </button>
                </form>
            </li>
        </ul>
    </div>
</header>
