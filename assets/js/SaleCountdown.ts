export interface SaleState {
    started: boolean;
    active: boolean;
    ended: boolean;
}

export default class SaleCountdown {
    private readonly start: number;
    private readonly end: number;
    private readonly compact: HTMLElement[];
    private readonly countdownLabels: HTMLElement[];
    private readonly labels: HTMLElement[];
    private readonly countdowns: HTMLElement[];
    private readonly activeOnly: HTMLElement[];
    private readonly millisecondsUnits: HTMLElement[];
    private readonly millisecondsSeparators: HTMLElement[];
    private readonly segments: [elements: HTMLElement[], value: number, digits: number][];
    private interval: NodeJS.Timeout | undefined;
    private frame: number | undefined;

    constructor(
        private readonly root: HTMLElement,
        private readonly onUpdate?: (state: SaleState) => void,
    ) {
        this.start = Date.parse(root.dataset.saleStart!);
        this.end = Date.parse(root.dataset.saleEnd!);
        this.compact = [...root.querySelectorAll<HTMLElement>('[data-sale-compact]')];
        this.countdownLabels = [...root.querySelectorAll<HTMLElement>('[data-sale-countdown-label]')];
        this.labels = [...root.querySelectorAll<HTMLElement>('[data-sale-label]')];
        this.countdowns = [...root.querySelectorAll<HTMLElement>('.sale-countdown')];
        this.millisecondsUnits = [...root.querySelectorAll<HTMLElement>('[data-sale-milliseconds-unit]')];
        this.millisecondsSeparators = [...root.querySelectorAll<HTMLElement>('[data-sale-milliseconds-separator]')];
        this.activeOnly = [...root.querySelectorAll<HTMLElement>('[data-sale-active-only]')];
        if (root.hasAttribute('data-sale-active-only')) {
            this.activeOnly.push(root);
        }

        this.segments = [
            [[...root.querySelectorAll<HTMLElement>('[data-sale-days]')], 0, 1],
            [[...root.querySelectorAll<HTMLElement>('[data-sale-hours]')], 0, 2],
            [[...root.querySelectorAll<HTMLElement>('[data-sale-minutes]')], 0, 2],
            [[...root.querySelectorAll<HTMLElement>('[data-sale-seconds]')], 0, 2],
            [[...root.querySelectorAll<HTMLElement>('[data-sale-milliseconds]')], 0, 3],
        ];

        this.refresh();
        document.addEventListener('visibilitychange', this.refresh);
    }

    private readonly refresh = (): void => this.schedule(this.update());

    private update(): boolean {
        const now = Date.now();
        const started = now >= this.start;
        const active = started && now < this.end;
        const target = started ? this.end : this.start;
        const difference = Math.max(0, target - now);
        const remaining = Math.floor(difference / 1000);
        const precise = difference > 0 && difference <= 86400000;
        const urgent = difference > 0 && difference <= 21600000;
        const ended = started && !active;
        let compact: string;
        if (remaining >= 86400) {
            compact = `${Math.floor(remaining / 86400)}d ${
                (Math.floor(remaining / 3600) % 24).toString().padStart(2, '0')
            }h`;
        } else if (remaining >= 3600) {
            compact = `${Math.floor(remaining / 3600)}h ${
                (Math.floor(remaining / 60) % 60).toString().padStart(2, '0')
            }m`;
        } else if (remaining >= 60) {
            compact = `${Math.floor(remaining / 60)}m ${(remaining % 60).toString().padStart(2, '0')}s`;
        } else {
            compact = `${remaining}s`;
        }
        const countdownLabel = ended ? 'Ended' : active ? 'Ends In' : 'Starts In';
        const saleLabel = ended ? 'Sale Ended' : active ? 'Active Sale' : 'Upcoming Sale';

        for (const element of this.activeOnly) {
            element.hidden = !active;
        }
        for (const element of this.compact) {
            element.textContent = compact;
        }
        for (const element of this.countdownLabels) {
            element.textContent = countdownLabel;
        }
        for (const element of this.labels) {
            element.textContent = active && element.dataset.saleLabel ? element.dataset.saleLabel : saleLabel;
        }
        for (const countdown of this.countdowns) {
            countdown.classList.toggle('urgent', urgent);
            countdown.classList.toggle('upcoming', !started);
        }

        this.segments[0][1] = Math.floor(remaining / 86400);
        this.segments[1][1] = Math.floor(remaining / 3600) % 24;
        this.segments[2][1] = Math.floor(remaining / 60) % 60;
        this.segments[3][1] = remaining % 60;
        this.segments[4][1] = difference % 1000;

        let first = true;
        for (const [elements, value, digits] of this.segments) {
            const highlighted: boolean = first && value > 0;
            first &&= !highlighted;

            for (const element of elements) {
                element.textContent = value.toString().padStart(digits, '0');
                element.classList.toggle('sale-leading-zero', first && value === 0);
                element.classList.toggle('sale-highlight', highlighted);
            }
        }
        for (const element of [...this.millisecondsUnits, ...this.millisecondsSeparators]) {
            element.hidden = !precise;
        }

        this.onUpdate?.({started, active, ended});

        return precise && this.millisecondsUnits.length > 0;
    }

    private schedule(precise: boolean): void {
        if (this.interval !== undefined) {
            clearInterval(this.interval);
            this.interval = undefined;
        }
        if (this.frame !== undefined) {
            cancelAnimationFrame(this.frame);
            this.frame = undefined;
        }
        if (document.hidden || Date.now() >= this.end) {
            return;
        }

        if (precise) {
            const tick = () => {
                const precise = this.update();
                if (precise && !document.hidden) {
                    this.frame = requestAnimationFrame(tick);
                } else {
                    this.frame = undefined;
                    this.schedule(precise);
                }
            };
            this.frame = requestAnimationFrame(tick);
        } else {
            this.interval = setInterval(() => {
                if (this.update()) {
                    this.schedule(true);
                }
            }, 1000);
        }
    }
}
