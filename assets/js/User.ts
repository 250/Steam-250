interface RankingColumnsMessage {
    message: 'ranking columns';
    state: string | null;
}

export default class User {
    private static expiryTimer?: number;
    private static tier = 0;
    private static readonly originalLinks = new Map<HTMLAnchorElement, string>();

    static isLoggedIn() {
        return localStorage.hasOwnProperty('user') // S250.
            || localStorage.hasOwnProperty('whoami') // C250.
        ;
    }

    static checkLegacyLogin() {
        // Look up pre-existing logins once. During an outage don't retry on every page.
        const user = this.fetchUser();
        if (!user || user.expires || user.retryAfter > Date.now()) return;

        localStorage.setItem('user', JSON.stringify({...user, retryAfter: Date.now() + 60 * 60 * 1000}));
        this.syncLogin();
    }

    static async syncLogin() {
        const previous = localStorage.getItem('user');
        let response: Response, body: string;
        try {
            response = await fetch(`${process.env.CLUB_250_BASE_URL}/api/whoami`, {credentials: 'include'});
            body = await response.text();
        } catch (error) {
            return console.error('Login sync failed:', error);
        }

        // A different tab may have signed in or out while the request was in flight.
        if (localStorage.getItem('user') !== previous) return;

        if (response.status === 403 && body === '1') {
            this.syncLogout();
            this.syncLoginUi();

            return;
        }

        if (!response.ok) {
            return console.error('Login sync failed:', response.status, response.statusText, body);
        }

        const [userId, identity, noads, tier, expires] = body.split("\0", 5);
        const avatar = identity.match(/^(?:\d+\/[\da-z]{40}\..{3}|[\da-z]{40})/)?.[0];

        localStorage.setItem('user', JSON.stringify({
            id: userId,
            avatar,
            name: avatar ? identity.substring(avatar.length) : 'ERROR',
            noads: noads === '1',
            tier: +tier,
            expires: +expires,
        }));

        this.postClub250Message('login synced');

        S250.tryRemoveAds();
        this.syncLoginUi();
        this.syncGames();
    }

    static syncLogout() {
        localStorage.removeItem('user');

        this.postClub250Message('logout synced');
    }

    static syncGames() {
        this.postClub250Message('games');

        addEventListener('message', message => {
            if (message.source !== parent || message.origin !== process.env.CLUB_250_BASE_URL) {
                console.debug(`Sync games: ignoring message from: "${message.origin}".`);

                return;
            }

            console.debug('C250:', message.data);

            if (message.data.message === 'games') {
                localStorage.setItem('games', message.data.games);
                localStorage.setItem('games.date', message.data.modified);
            }
        });

        // Remove old games format by detecting date stamp.
        if (!localStorage.getItem('games.date')) {
            localStorage.removeItem('games');
        }
    }

    static syncRankingColumns() {
        const storageKey = 'ranking.columns';
        const postState = () => {
            const state = localStorage.getItem(storageKey);

            this.postClub250Message({message: 'ranking columns', state} satisfies RankingColumnsMessage);
        };

        this.postClub250Message('ranking columns');

        addEventListener('message', message => {
            if (message.source !== parent || message.origin !== process.env.CLUB_250_BASE_URL) {
                console.debug(`Sync ranking columns: ignoring message from: "${message.origin}".`);

                return;
            }

            if (this.isRankingColumnsMessage(message.data) && message.data.state !== null) {
                const remoteModified = this.readRankingColumnsModified(message.data.state);
                const localModified = this.readRankingColumnsModified(localStorage.getItem(storageKey));

                if (remoteModified !== null && (localModified === null || remoteModified >= localModified)) {
                    localStorage.setItem(storageKey, message.data.state);
                }
            }
        });
        addEventListener('storage', event => event.key === storageKey && postState());

        postState();
    }

    static syncLoginUi() {
        const userBar = document.querySelector('#header > :last-child');
        if (!userBar) return;

        let user = this.fetchUser();
        if (!S250.isClub250()) {
            clearTimeout(this.expiryTimer);
            if (user?.expires) {
                const remaining = user.expires * 1000 - Date.now();
                if (remaining <= 0) {
                    this.syncLogout();
                    user = undefined;
                } else {
                    // A full session exceeds the signed 32-bit timeout limit. Recheck storage when the timer fires.
                    this.expiryTimer = window.setTimeout(() => this.syncLoginUi(), Math.min(remaining, 2147483647));
                }
            }

            userBar.classList.toggle('lin', !!user);
            userBar.classList.toggle('lout', !user);
            if (user) this.updateUserBar();
        }

        this.updateNavigation(user?.tier ?? 0);
    }

    private static updateNavigation(tier: number) {
        if (tier === this.tier) return;

        if (!tier) {
            this.originalLinks.forEach((href, link) => link.href = href);
            this.originalLinks.clear();
        } else if (!this.tier) {
            this.rewriteTagLinks();
            this.rewriteRankingLinks();
        }

        this.tier = tier;
        document.querySelectorAll<HTMLElement>('nav .micro.tier' + (S250.isClub250() ? '' : ', #body .micro.tier'))
            .forEach(e => {
                const required = +[...e.classList].find(s => /^t\d$/.test(s))!.substring(1);

                e.style.display = tier >= required ? 'none' : '';
            });
    }

    private static rewriteTagLinks() {
        document.querySelectorAll<HTMLAnchorElement>('a[data-id]').forEach(a => {
            if (new RegExp('^https://[^/]+/tag/').test(a.href)) {
                this.originalLinks.set(a, a.href);
                a.href = `${process.env.CLUB_250_BASE_URL}/tag/${a.dataset.id}`;
            }
        });
    }

    private static rewriteRankingLinks() {
        document.querySelectorAll<HTMLAnchorElement>('a[href*="/top250"], a[href*="/hidden_gems"]').forEach(a => {
            const match = new RegExp('^https://[^/]+/(top250|hidden_gems)\\b').exec(a.href);

            if (match) {
                this.originalLinks.set(a, a.href);
                a.href = `${process.env.CLUB_250_BASE_URL}/ranking/${match[1] === 'top250' ? '250' : 'gems'}${a.hash}`;
            }
        });
    }

    private static updateUserBar() {
        const IMAGE_BASE_URL = 'https://cdn.cloudflare.steamstatic.com/steamcommunity/public/images';

        const user = this.fetchUser();

        const a = document.querySelector<HTMLAnchorElement>('#header .user-avatar');
        if (!a) return;
        a.href = `${process.env.CLUB_250_BASE_URL}/me`;
        a.replaceChildren();

        const src = user.avatar.includes('/')
            ? `${IMAGE_BASE_URL}/items/${user.avatar}`
            : `${IMAGE_BASE_URL}/avatars/${user.avatar.substring(0, 2)}/${user.avatar}_full.jpg'`;

        a.insertAdjacentHTML(
            'afterbegin',
            `<span title="${user.name}'s profile"><img alt="${user.name}" src="${src}"></span>`
        );
    }

    private static fetchUser() {
        const userJson = localStorage.getItem('user');
        if (!userJson) return;

        return JSON.parse(userJson);
    }

    private static isRankingColumnsMessage(message: unknown): message is RankingColumnsMessage {
        if (typeof message !== 'object' || message === null) {
            return false;
        }

        const candidate = message as Partial<RankingColumnsMessage>;

        return candidate.message === 'ranking columns'
            && (typeof candidate.state === 'string' || candidate.state === null);
    }

    private static readRankingColumnsModified(state: string | null): number | null {
        if (state === null) {
            return 0;
        }

        try {
            const parsed = JSON.parse(state) as {modified?: unknown};

            return typeof parsed.modified === 'number' && Number.isFinite(parsed.modified) && parsed.modified >= 0
                ? parsed.modified
                : null;
        } catch {
            return null;
        }
    }

    private static formatTimePlayed(minutes: number) {
        return minutes < 60 ? minutes + ' minute' + (minutes !== 1 ? 's' : '')
            : (minutes / 60).toFixed(1) + ' hour' + (minutes !== 60 ? 's' : '');
    }

    private static postClub250Message(message: unknown) {
        if (parent !== window) {
            console.debug('>C250:', message);

            parent.postMessage(message, process.env.CLUB_250_BASE_URL!);
        }
    }
};
