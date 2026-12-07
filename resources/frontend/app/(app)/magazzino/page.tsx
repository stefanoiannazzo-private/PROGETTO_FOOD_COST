"use client";

/** NUOVO (D49) — Magazzino: giacenze, movimenti, inventario, vendite senza comande, differenze. */
import { useEffect, useMemo, useState } from "react";
import { useQuery, useQueryClient } from "@tanstack/react-query";
import { api } from "@/lib/api";
import { dateTime, euro, num } from "@/lib/num";
import { useCan } from "@/lib/session";
import { PageHead } from "@/components/AppShell";
import { AsyncPicker, type PickerOption } from "@/components/AsyncPicker";
import {
    Confirm,
    Drawer,
    Empty,
    ErrorBox,
    Field,
    Icon,
    NumberInput,
    Skeleton,
    errorMessage,
    useDebounced,
    useToast,
} from "@/components/ui";

type Tab = "giacenze" | "movimenti" | "inventario" | "vendite" | "differenze";
const TABS: Array<[Tab, string]> = [
    ["giacenze", "Giacenze"],
    ["movimenti", "Movimenti"],
    ["inventario", "Inventario"],
    ["vendite", "Vendite senza comande"],
    ["differenze", "Differenze"],
];
const UNIT_LABEL: Record<string, string> = { kg: "kg", l: "l", pz: "pz" };
const today = () =>
    new Date(Date.now() - new Date().getTimezoneOffset() * 60000)
        .toISOString()
        .slice(0, 10);

interface Summary {
    started: string | null;
    openCount: string | null;
    data: Array<{
        id: string;
        code: string;
        name: string;
        category: string | null;
        unit: string;
        qty: string;
        minStock: string | null;
        low: boolean;
        value: string | null;
        unitCost: string | null;
    }>;
    meta: {
        total: number;
        page: number;
        pageSize: number;
        value: string | null;
        low: number;
    };
}

export default function StockPage() {
    const [tab, setTab] = useState<Tab>(() => {
        const t = new URLSearchParams(window.location.search).get(
            "tab",
        ) as Tab | null;
        return t && TABS.some(([k]) => k === t) ? t : "giacenze";
    });
    const go = (t: Tab) => {
        setTab(t);
        window.history.replaceState(null, "", `/magazzino?tab=${t}`);
    };
    const summary = useQuery({
        queryKey: ["stock", "summary-head"],
        queryFn: () => api.get<Summary>("/stock/summary", { pageSize: 1 }),
    });
    const started = summary.data?.started ?? null;
    const [openCount, setOpenCount] = useState<string | null>(null);
    const toast = useToast();

    return (
        <>
            <PageHead
                title="Magazzino"
                sub="Giacenze e valore: carichi dalle fatture, scarichi dalle vendite, sprechi e inventari. Il valore è calcolato con l’ultimo prezzo d’acquisto."
            />
            {summary.isLoading ? (
                <Skeleton rows={4} />
            ) : summary.error ? (
                <ErrorBox
                    error={summary.error}
                    retry={() => void summary.refetch()}
                />
            ) : !started && !openCount ? (
                <div className="card card-pad stack">
                    <Empty title="Il magazzino parte dal primo inventario">
                        Conta la merce che hai adesso (anche un po’ alla volta,
                        categoria per categoria) e chiudi l’inventario: da quel
                        momento le fatture caricano il magazzino e le vendite lo
                        scaricano.
                    </Empty>
                    <div className="row" style={{ justifyContent: "center" }}>
                        <button
                            className="btn primary"
                            onClick={async () => {
                                try {
                                    const r = summary.data?.openCount
                                        ? { id: summary.data.openCount }
                                        : await api.post<{ id: string }>(
                                              "/stock/counts",
                                              {},
                                          );
                                    setOpenCount(r.id);
                                    go("inventario");
                                } catch (e) {
                                    toast(errorMessage(e), "err");
                                }
                            }}
                        >
                            <Icon name="check" />{" "}
                            {summary.data?.openCount
                                ? "Continua il primo inventario"
                                : "Inizia il primo inventario"}
                        </button>
                    </div>
                </div>
            ) : (
                <>
                    {started ? (
                        <div
                            className="seg"
                            role="tablist"
                            aria-label="Sezioni del magazzino"
                            style={{ marginBottom: 14 }}
                        >
                            {TABS.map(([k, label]) => (
                                <button
                                    key={k}
                                    type="button"
                                    role="tab"
                                    aria-pressed={tab === k}
                                    aria-selected={tab === k}
                                    onClick={() => go(k)}
                                >
                                    {label}
                                </button>
                            ))}
                        </div>
                    ) : null}
                    {tab === "giacenze" ? <Levels /> : null}
                    {tab === "movimenti" ? <Movements /> : null}
                    {tab === "inventario" ? (
                        <Counts
                            started={!!started}
                            initialOpen={openCount}
                            onOpened={() => setOpenCount(null)}
                        />
                    ) : null}
                    {tab === "vendite" ? <Sales /> : null}
                    {tab === "differenze" ? <Differences /> : null}
                </>
            )}
        </>
    );
}

/* ------------------------------------------------------------------ giacenze */

function Levels() {
    const can = useCan();
    const toast = useToast();
    const [text, setText] = useState("");
    const [filter, setFilter] = useState("all");
    const [page, setPage] = useState(1);
    const q = useDebounced(text, 250);
    useEffect(() => setPage(1), [q, filter]);
    const list = useQuery({
        queryKey: ["stock", "summary", q, filter, page],
        queryFn: () =>
            api.get<Summary>("/stock/summary", {
                q,
                filter,
                page,
                pageSize: 50,
            }),
    });
    const showCosts = can("costs.read");
    const saveMin = async (id: string, v: string | null) => {
        try {
            await api.put(`/stock/min/${id}`, { minStock: v });
            void list.refetch();
        } catch (e) {
            toast(errorMessage(e), "err");
        }
    };
    const m = list.data?.meta;
    return (
        <div className="stack">
            <div className="grid-3" style={{ gap: 12 }}>
                {showCosts ? (
                    <div className="card card-pad">
                        <div className="small faint">Valore del magazzino</div>
                        <div style={{ fontSize: 24, fontWeight: 600 }}>
                            {m?.value != null ? euro(m.value) : "—"}
                        </div>
                    </div>
                ) : null}
                <button
                    type="button"
                    className="card card-pad"
                    style={{ textAlign: "left", cursor: "pointer" }}
                    onClick={() => setFilter(filter === "low" ? "all" : "low")}
                >
                    <div className="small faint">Sotto la scorta minima</div>
                    <div
                        style={{
                            fontSize: 24,
                            fontWeight: 600,
                            color: m?.low ? "var(--warn)" : undefined,
                        }}
                    >
                        {m?.low ?? 0}
                    </div>
                </button>
            </div>
            <div className="card card-pad row wrap" style={{ gap: 10 }}>
                <input
                    className="input"
                    style={{ maxWidth: 280 }}
                    placeholder="Cerca prodotto o codice"
                    value={text}
                    onChange={(e) => setText(e.target.value)}
                    aria-label="Cerca"
                />
                <select
                    className="input"
                    style={{ width: "auto" }}
                    value={filter}
                    onChange={(e) => setFilter(e.target.value)}
                    aria-label="Filtro"
                >
                    <option value="all">Tutti i prodotti</option>
                    <option value="stocked">Con giacenza</option>
                    <option value="low">Sotto scorta</option>
                    <option value="negative">Giacenza negativa</option>
                </select>
            </div>
            {list.isLoading ? (
                <Skeleton />
            ) : list.error ? (
                <ErrorBox
                    error={list.error}
                    retry={() => void list.refetch()}
                />
            ) : !list.data?.data.length ? (
                <div className="card card-pad">
                    <Empty title="Nessun prodotto">
                        Cambia la ricerca o il filtro.
                    </Empty>
                </div>
            ) : (
                <div className="card" style={{ overflowX: "auto" }}>
                    <table className="table">
                        <thead>
                            <tr>
                                <th>Prodotto</th>
                                <th style={{ textAlign: "right" }}>Giacenza</th>
                                <th style={{ width: 170 }}>Scorta minima</th>
                                {showCosts ? (
                                    <th style={{ textAlign: "right" }}>
                                        Valore
                                    </th>
                                ) : null}
                            </tr>
                        </thead>
                        <tbody>
                            {list.data.data.map((r) => (
                                <tr key={r.id}>
                                    <td>
                                        <a
                                            className="link"
                                            href={`/magazzino?tab=movimenti&prodotto=${r.id}`}
                                            onClick={(e) => {
                                                e.preventDefault();
                                                window.location.href = `/magazzino?tab=movimenti&prodotto=${r.id}`;
                                            }}
                                        >
                                            {r.name}
                                        </a>
                                        {r.low ? (
                                            <span
                                                className="badge warn"
                                                style={{ marginLeft: 6 }}
                                            >
                                                sotto scorta
                                            </span>
                                        ) : null}
                                        <div className="small faint">
                                            {r.category ?? ""}
                                        </div>
                                    </td>
                                    <td
                                        style={{
                                            textAlign: "right",
                                            color:
                                                Number(r.qty) < 0
                                                    ? "var(--err)"
                                                    : undefined,
                                        }}
                                    >
                                        {num(r.qty)} {UNIT_LABEL[r.unit]}
                                    </td>
                                    <td>
                                        <MinStockInput
                                            value={r.minStock}
                                            unit={r.unit}
                                            onSave={(v) =>
                                                void saveMin(r.id, v)
                                            }
                                        />
                                    </td>
                                    {showCosts ? (
                                        <td style={{ textAlign: "right" }}>
                                            {r.value != null ? (
                                                euro(r.value)
                                            ) : (
                                                <span className="faint">—</span>
                                            )}
                                        </td>
                                    ) : null}
                                </tr>
                            ))}
                        </tbody>
                    </table>
                    <Pager
                        page={page}
                        total={list.data.meta.total}
                        pageSize={50}
                        onPage={setPage}
                    />
                </div>
            )}
        </div>
    );
}

function MinStockInput({
    value,
    unit,
    onSave,
}: {
    value: string | null;
    unit: string;
    onSave: (v: string | null) => void;
}) {
    const [v, setV] = useState<string | null>(value);
    useEffect(() => setV(value), [value]);
    return (
        <NumberInput
            value={v}
            onChange={setV}
            onBlur={() => v !== value && onSave(v)}
            suffix={UNIT_LABEL[unit]}
            ariaLabel="Scorta minima"
            placeholder="—"
        />
    );
}

function Pager({
    page,
    total,
    pageSize,
    onPage,
}: {
    page: number;
    total: number;
    pageSize: number;
    onPage: (p: number) => void;
}) {
    const pages = Math.max(1, Math.ceil(total / pageSize));
    if (pages <= 1) return null;
    return (
        <div
            className="row"
            style={{ justifyContent: "flex-end", gap: 8, padding: 10 }}
        >
            <span className="small faint">{total} elementi</span>
            <button
                className="btn sm"
                disabled={page <= 1}
                onClick={() => onPage(page - 1)}
                aria-label="Pagina precedente"
            >
                ‹
            </button>
            <span className="small">
                {page} / {pages}
            </span>
            <button
                className="btn sm"
                disabled={page >= pages}
                onClick={() => onPage(page + 1)}
                aria-label="Pagina successiva"
            >
                ›
            </button>
        </div>
    );
}

/* ------------------------------------------------------------------ movimenti */

interface Movement {
    id: string;
    ingredientId: string;
    name: string;
    at: string;
    qty: string;
    unit: string;
    kind: string;
    kindLabel: string;
    label: string | null;
    note: string | null;
    value: string | null;
}

const productOptions = async (
    q: string,
    signal?: AbortSignal,
): Promise<PickerOption[]> => {
    const r = await api.get<{
        data: Array<{
            id: string;
            name: string;
            code: string;
            packageUnit: string;
            category: string | null;
        }>;
    }>("/ingredients", { q, pageSize: 20 }, signal);
    return r.data.map((i) => ({
        id: i.id,
        label: i.name,
        sub: [i.code, i.category].filter(Boolean).join(" · "),
        packageUnit: i.packageUnit,
    }));
};

function Movements() {
    const qc = useQueryClient();
    const toast = useToast();
    const [kind, setKind] = useState("all");
    const [page, setPage] = useState(1);
    const [product, setProduct] = useState<string | null>(() =>
        new URLSearchParams(window.location.search).get("prodotto"),
    );
    const [add, setAdd] = useState<null | "manual_in" | "waste">(null);
    useEffect(() => setPage(1), [kind, product]);
    const list = useQuery({
        queryKey: ["stock", "movements", kind, page, product],
        queryFn: () =>
            api.get<{ data: Movement[]; meta: { total: number } }>(
                "/stock/movements",
                {
                    kind,
                    page,
                    pageSize: 50,
                    ingredientId: product ?? undefined,
                },
            ),
    });
    const del = async (id: string) => {
        try {
            await api.del(`/stock/movements/${id}`);
            void qc.invalidateQueries({ queryKey: ["stock"] });
        } catch (e) {
            toast(errorMessage(e), "err");
        }
    };
    return (
        <div className="stack">
            <div className="card card-pad row wrap" style={{ gap: 10 }}>
                <select
                    className="input"
                    style={{ width: "auto" }}
                    value={kind}
                    onChange={(e) => setKind(e.target.value)}
                    aria-label="Tipo di movimento"
                >
                    <option value="all">Tutti i movimenti</option>
                    <option value="invoice">Carichi da fattura</option>
                    <option value="sale">Vendite (comande)</option>
                    <option value="manual_sale">Vendite registrate</option>
                    <option value="manual_in">Carichi a mano</option>
                    <option value="waste">Sprechi</option>
                    <option value="inventory">Rettifiche da inventario</option>
                </select>
                {product ? (
                    <button
                        className="btn sm ghost"
                        onClick={() => setProduct(null)}
                    >
                        <Icon name="x" /> Tutti i prodotti
                    </button>
                ) : null}
                <span className="grow" />
                <button className="btn" onClick={() => setAdd("manual_in")}>
                    <Icon name="plus" /> Carico a mano
                </button>
                <button className="btn" onClick={() => setAdd("waste")}>
                    <Icon name="trash" /> Segna spreco
                </button>
            </div>
            {list.isLoading ? (
                <Skeleton />
            ) : list.error ? (
                <ErrorBox error={list.error} />
            ) : !list.data?.data.length ? (
                <div className="card card-pad">
                    <Empty title="Nessun movimento">
                        Carichi, vendite, sprechi e inventari compariranno qui.
                    </Empty>
                </div>
            ) : (
                <div className="card" style={{ overflowX: "auto" }}>
                    <table className="table">
                        <thead>
                            <tr>
                                <th>Quando</th>
                                <th>Prodotto</th>
                                <th>Movimento</th>
                                <th style={{ textAlign: "right" }}>Quantità</th>
                                <th style={{ textAlign: "right" }}>Valore</th>
                                <th />
                            </tr>
                        </thead>
                        <tbody>
                            {list.data.data.map((m) => (
                                <tr key={m.id}>
                                    <td className="small">{dateTime(m.at)}</td>
                                    <td>{m.name}</td>
                                    <td>
                                        {m.kindLabel}
                                        <div className="small faint">
                                            {[m.label, m.note]
                                                .filter(Boolean)
                                                .join(" · ")}
                                        </div>
                                    </td>
                                    <td
                                        style={{
                                            textAlign: "right",
                                            color:
                                                Number(m.qty) < 0
                                                    ? "var(--err)"
                                                    : "var(--ok)",
                                            whiteSpace: "nowrap",
                                        }}
                                    >
                                        {Number(m.qty) > 0 ? "+" : ""}
                                        {num(m.qty)} {UNIT_LABEL[m.unit]}
                                    </td>
                                    <td style={{ textAlign: "right" }}>
                                        {m.value != null ? euro(m.value) : ""}
                                    </td>
                                    <td>
                                        {m.kind === "manual_in" ||
                                        m.kind === "waste" ? (
                                            <button
                                                className="btn sm ghost"
                                                onClick={() => void del(m.id)}
                                                aria-label="Elimina movimento"
                                                title="Elimina"
                                            >
                                                <Icon name="trash" />
                                            </button>
                                        ) : null}
                                    </td>
                                </tr>
                            ))}
                        </tbody>
                    </table>
                    <Pager
                        page={page}
                        total={list.data.meta.total}
                        pageSize={50}
                        onPage={setPage}
                    />
                </div>
            )}
            {add ? (
                <MovementDrawer
                    kind={add}
                    onClose={() => setAdd(null)}
                    onSaved={() => {
                        setAdd(null);
                        void qc.invalidateQueries({ queryKey: ["stock"] });
                    }}
                />
            ) : null}
        </div>
    );
}

function MovementDrawer({
    kind,
    onClose,
    onSaved,
}: {
    kind: "manual_in" | "waste";
    onClose: () => void;
    onSaved: () => void;
}) {
    const toast = useToast();
    const [prod, setProd] = useState<{
        id: string;
        label: string;
        packageUnit?: string;
    } | null>(null);
    const [qty, setQty] = useState<string | null>(null);
    const [unit, setUnit] = useState("kg");
    const [note, setNote] = useState("");
    const [date, setDate] = useState(today());
    const [busy, setBusy] = useState(false);
    const [error, setError] = useState("");
    const save = async () => {
        setError("");
        if (!prod || !(Number(qty) > 0)) {
            setError("Scegli il prodotto e la quantità.");
            return;
        }
        setBusy(true);
        try {
            await api.post("/stock/movements", {
                ingredientId: prod.id,
                kind,
                qty,
                unit,
                note: note || null,
                date,
            });
            toast(kind === "waste" ? "Spreco registrato" : "Carico registrato");
            onSaved();
        } catch (e) {
            setError(errorMessage(e));
        } finally {
            setBusy(false);
        }
    };
    return (
        <Drawer
            title={kind === "waste" ? "Segna spreco" : "Carico a mano"}
            onClose={onClose}
            footer={
                <>
                    <button className="btn" onClick={onClose}>
                        Annulla
                    </button>
                    <button
                        className="btn primary"
                        onClick={() => void save()}
                        disabled={busy}
                    >
                        {busy ? "Salvo…" : "Registra"}
                    </button>
                </>
            }
        >
            <div className="stack">
                <p className="small muted" style={{ margin: 0 }}>
                    {kind === "waste"
                        ? "Merce buttata, scaduta, rotta o consumata fuori dalle ricette (pasto del personale, assaggi…): esce dal magazzino e compare tra le differenze."
                        : "Merce entrata senza fattura XML (acquisto al mercato, scontrino, trasferimento da un altro locale)."}
                </p>
                <Field label="Prodotto" required>
                    <AsyncPicker
                        queryKey="stock-products"
                        fetchOptions={productOptions}
                        value={prod}
                        onSelect={(o) => {
                            const pu = String(o.packageUnit ?? "kg");
                            setProd({
                                id: o.id,
                                label: o.label,
                                packageUnit: pu,
                            });
                            setUnit(
                                ["g", "kg"].includes(pu)
                                    ? "kg"
                                    : ["ml", "cl", "l"].includes(pu)
                                      ? "l"
                                      : "pz",
                            );
                        }}
                        ariaLabel="Prodotto"
                        autoFocus
                    />
                </Field>
                <div className="grid-3">
                    <Field label="Quantità" required>
                        <NumberInput
                            value={qty}
                            onChange={setQty}
                            ariaLabel="Quantità"
                        />
                    </Field>
                    <Field label="Unità">
                        <select
                            className="input"
                            value={unit}
                            onChange={(e) => setUnit(e.target.value)}
                        >
                            {["g", "kg", "ml", "l", "pz"].map((u) => (
                                <option key={u} value={u}>
                                    {u}
                                </option>
                            ))}
                        </select>
                    </Field>
                    <Field label="Data">
                        <input
                            className="input"
                            type="date"
                            value={date}
                            max={today()}
                            onChange={(e) => setDate(e.target.value)}
                        />
                    </Field>
                </div>
                <Field label="Nota">
                    <input
                        className="input"
                        value={note}
                        onChange={(e) => setNote(e.target.value)}
                        placeholder={
                            kind === "waste"
                                ? "es. scaduta, caduta, pasto personale"
                                : "es. mercato del sabato"
                        }
                    />
                </Field>
                {error ? <div className="alert err">{error}</div> : null}
            </div>
        </Drawer>
    );
}

/* ------------------------------------------------------------------ inventario */

interface CountDetail {
    id: string;
    status: "open" | "closed";
    initial: boolean;
    createdAt: string;
    closedAt: string | null;
    products: Array<{
        id: string;
        code: string;
        name: string;
        category: string;
        unit: string;
        counted: string | null;
        theoretical: string | null;
    }>;
}

function Counts({
    started,
    initialOpen,
    onOpened,
}: {
    started: boolean;
    initialOpen?: string | null;
    onOpened?: () => void;
}) {
    const qc = useQueryClient();
    const toast = useToast();
    const list = useQuery({
        queryKey: ["stock", "counts"],
        queryFn: () =>
            api.get<{
                data: Array<{
                    id: string;
                    status: string;
                    initial: boolean;
                    lines: number;
                    createdAt: string;
                    closedAt: string | null;
                }>;
            }>("/stock/counts"),
    });
    const [open, setOpen] = useState<string | null>(initialOpen ?? null);
    const current = list.data?.data.find((c) => c.status === "open");
    const start = async () => {
        try {
            const r = await api.post<{ id: string }>("/stock/counts", {});
            setOpen(r.id);
            void qc.invalidateQueries({ queryKey: ["stock"] });
        } catch (e) {
            toast(errorMessage(e), "err");
        }
    };
    if (open)
        return (
            <CountSheet
                id={open}
                onBack={() => {
                    setOpen(null);
                    onOpened?.();
                    void qc.invalidateQueries({ queryKey: ["stock"] });
                }}
            />
        );
    return (
        <div className="stack">
            <div className="card card-pad row wrap" style={{ gap: 10 }}>
                <div className="grow small muted">
                    {started
                        ? "Conta la merce quando vuoi (anche solo una categoria): alla chiusura la giacenza dei prodotti contati viene corretta e la differenza finisce in «Differenze»."
                        : "Il primo inventario avvia il magazzino: conta quello che hai adesso. I prodotti che non conti partono da zero."}
                </div>
                {current ? (
                    <button
                        className="btn primary"
                        onClick={() => setOpen(current.id)}
                    >
                        Continua l’inventario ({current.lines} contati)
                    </button>
                ) : (
                    <button
                        className="btn primary"
                        onClick={() => void start()}
                    >
                        <Icon name="plus" />{" "}
                        {started
                            ? "Nuovo inventario"
                            : "Inizia il primo inventario"}
                    </button>
                )}
            </div>
            {list.data?.data.filter((c) => c.status === "closed").length ? (
                <div className="card" style={{ overflowX: "auto" }}>
                    <table className="table">
                        <thead>
                            <tr>
                                <th>Chiuso il</th>
                                <th>Tipo</th>
                                <th style={{ textAlign: "right" }}>
                                    Prodotti contati
                                </th>
                                <th />
                            </tr>
                        </thead>
                        <tbody>
                            {list.data.data
                                .filter((c) => c.status === "closed")
                                .map((c) => (
                                    <tr key={c.id}>
                                        <td>{dateTime(c.closedAt)}</td>
                                        <td>
                                            {c.initial
                                                ? "Primo inventario"
                                                : "Inventario"}
                                        </td>
                                        <td style={{ textAlign: "right" }}>
                                            {c.lines}
                                        </td>
                                        <td>
                                            <button
                                                className="btn sm ghost"
                                                onClick={() => setOpen(c.id)}
                                            >
                                                Apri
                                            </button>
                                        </td>
                                    </tr>
                                ))}
                        </tbody>
                    </table>
                </div>
            ) : null}
        </div>
    );
}

function CountSheet({ id, onBack }: { id: string; onBack: () => void }) {
    const toast = useToast();
    const q = useQuery({
        queryKey: ["stock", "count", id],
        queryFn: () => api.get<CountDetail>(`/stock/counts/${id}`),
    });
    const [values, setValues] = useState<Record<string, string | null>>({});
    const [text, setText] = useState("");
    const [onlyMissing, setOnlyMissing] = useState(false);
    const [cat, setCat] = useState<string | null>(null);
    const [confirm, setConfirm] = useState<"close" | "delete" | null>(null);
    const [busy, setBusy] = useState(false);
    const d = q.data;
    useEffect(() => {
        if (d)
            setValues(
                Object.fromEntries(d.products.map((p) => [p.id, p.counted])),
            );
    }, [d]);
    const cats = useMemo(
        () => [...new Set((d?.products ?? []).map((p) => p.category))],
        [d],
    );
    const editable = d?.status === "open";
    const save = async (pid: string, v: string | null) => {
        try {
            await api.put(`/stock/counts/${id}/lines`, {
                ingredientId: pid,
                counted: v,
            });
        } catch (e) {
            toast(errorMessage(e), "err");
        }
    };
    const close = async () => {
        setBusy(true);
        try {
            const r = await api.post<{
                counted: number;
                adjusted: number;
                initial: boolean;
                diffValue: string | null;
            }>(`/stock/counts/${id}/close`, {});
            toast(
                r.initial
                    ? `Magazzino avviato con ${r.counted} prodotti`
                    : `Inventario chiuso: ${r.adjusted} giacenze corrette${r.diffValue != null && Number(r.diffValue) !== 0 ? ` · differenza ${euro(r.diffValue)}` : ""}`,
            );
            onBack();
        } catch (e) {
            toast(errorMessage(e), "err");
        } finally {
            setBusy(false);
            setConfirm(null);
        }
    };
    const remove = async () => {
        try {
            await api.del(`/stock/counts/${id}`);
            onBack();
        } catch (e) {
            toast(errorMessage(e), "err");
        }
    };
    if (q.isLoading) return <Skeleton />;
    if (q.error || !d) return <ErrorBox error={q.error} />;
    const s = text.trim().toLowerCase();
    const shown = d.products.filter(
        (p) =>
            (!cat || p.category === cat) &&
            (!s ||
                p.name.toLowerCase().includes(s) ||
                p.code.toLowerCase().includes(s)) &&
            (!onlyMissing || values[p.id] == null),
    );
    const counted = Object.values(values).filter(
        (v) => v != null && v !== "",
    ).length;
    return (
        <div className="stack">
            <div className="card card-pad row wrap" style={{ gap: 10 }}>
                <button className="btn sm ghost" onClick={onBack}>
                    ← Inventari
                </button>
                <strong className="grow">
                    {d.initial ? "Primo inventario" : "Inventario"} · {counted}{" "}
                    contati su {d.products.length}
                </strong>
                {editable ? (
                    <>
                        <button
                            className="btn sm ghost"
                            onClick={() => setConfirm("delete")}
                        >
                            Elimina
                        </button>
                        <button
                            className="btn primary"
                            onClick={() => setConfirm("close")}
                            disabled={!counted}
                        >
                            <Icon name="check" /> Chiudi l’inventario
                        </button>
                    </>
                ) : (
                    <span className="badge">
                        chiuso il {dateTime(d.closedAt)}
                    </span>
                )}
            </div>
            <div className="card card-pad row wrap" style={{ gap: 10 }}>
                <input
                    className="input"
                    style={{ maxWidth: 240 }}
                    placeholder="Cerca prodotto"
                    value={text}
                    onChange={(e) => setText(e.target.value)}
                    aria-label="Cerca prodotto"
                />
                <select
                    className="input"
                    style={{ width: "auto" }}
                    value={cat ?? ""}
                    onChange={(e) => setCat(e.target.value || null)}
                    aria-label="Categoria"
                >
                    <option value="">Tutte le categorie</option>
                    {cats.map((c) => (
                        <option key={c} value={c}>
                            {c}
                        </option>
                    ))}
                </select>
                <label className="checkbox small">
                    <input
                        type="checkbox"
                        checked={onlyMissing}
                        onChange={(e) => setOnlyMissing(e.target.checked)}
                    />{" "}
                    Solo da contare
                </label>
            </div>
            <div className="card">
                {shown.map((p, i) => (
                    <div
                        key={p.id}
                        className="row"
                        style={{
                            gap: 10,
                            padding: "10px 14px",
                            borderTop: i
                                ? "1px solid var(--border)"
                                : undefined,
                            alignItems: "center",
                        }}
                    >
                        <div className="grow" style={{ minWidth: 0 }}>
                            <div>{p.name}</div>
                            <div className="small faint">
                                {p.category}
                                {!d.initial && p.theoretical != null
                                    ? ` · teorica ${num(p.theoretical)} ${UNIT_LABEL[p.unit]}`
                                    : ""}
                            </div>
                        </div>
                        <div style={{ width: 150 }}>
                            <NumberInput
                                value={values[p.id] ?? null}
                                onChange={(v) =>
                                    setValues((o) => ({ ...o, [p.id]: v }))
                                }
                                onBlur={() =>
                                    editable &&
                                    (values[p.id] ?? null) !==
                                        (p.counted ?? null) &&
                                    void save(p.id, values[p.id] ?? null)
                                }
                                suffix={UNIT_LABEL[p.unit]}
                                ariaLabel={`Quantità contata di ${p.name}`}
                                disabled={!editable}
                                placeholder="?"
                            />
                        </div>
                    </div>
                ))}
                {!shown.length ? (
                    <div className="card-pad small faint">
                        Nessun prodotto con questi filtri.
                    </div>
                ) : null}
            </div>
            {confirm === "close" ? (
                <Confirm
                    title="Chiudere l’inventario?"
                    message={
                        d.initial
                            ? `Il magazzino parte con i ${counted} prodotti contati; gli altri partono da zero. Da adesso fatture e vendite aggiornano le giacenze.`
                            : `La giacenza dei ${counted} prodotti contati viene corretta con quanto hai contato; la differenza va in «Differenze». Gli altri prodotti non cambiano.`
                    }
                    confirmLabel="Chiudi l’inventario"
                    busy={busy}
                    onConfirm={() => void close()}
                    onCancel={() => setConfirm(null)}
                />
            ) : null}
            {confirm === "delete" ? (
                <Confirm
                    title="Eliminare questo inventario?"
                    message="Le quantità contate finora vanno perse."
                    confirmLabel="Elimina"
                    danger
                    onConfirm={() => void remove()}
                    onCancel={() => setConfirm(null)}
                />
            ) : null}
        </div>
    );
}

/* ------------------------------------------------------------------ vendite senza comande */

const sellableOptions = async (
    q: string,
    signal?: AbortSignal,
): Promise<PickerOption[]> => {
    const r = await api.get<{
        data: Array<{
            type: "recipe" | "menu_item";
            id: string;
            name: string;
            code: string | null;
        }>;
    }>("/stock/sellables", { q }, signal);
    return r.data.map((x) => ({
        id: `${x.type}:${x.id}`,
        label: x.name,
        sub:
            x.type === "recipe"
                ? `Ricetta${x.code ? ` · ${x.code}` : ""}`
                : "Prodotto del menu",
    }));
};

function Sales() {
    const qc = useQueryClient();
    const toast = useToast();
    const [day, setDay] = useState(today());
    const [lines, setLines] = useState<
        Array<{ key: string; label: string; qty: string | null }>
    >([]);
    const [busy, setBusy] = useState(false);
    const [preview, setPreview] = useState<null | {
        file: File;
        okCount: number;
        errorCount: number;
        ok: Array<{ row: number; soldOn: string; name: string; qty: string }>;
        errors: Array<{ row: number; text: string; error: string }>;
    }>(null);
    const sales = useQuery({
        queryKey: ["stock", "sales", day],
        queryFn: () =>
            api.get<{
                data: Array<{
                    id: string;
                    soldOn: string;
                    name: string;
                    qty: string;
                    source: string;
                }>;
            }>("/stock/sales", { day }),
    });
    const register = async () => {
        const valid = lines.filter((l) => Number(l.qty) > 0);
        if (!valid.length) return;
        setBusy(true);
        try {
            await api.post("/stock/sales", {
                soldOn: day,
                lines: valid.map((l) => ({
                    type: l.key.split(":")[0],
                    id: l.key.split(":")[1],
                    qty: l.qty,
                })),
            });
            toast("Vendite registrate: magazzino scaricato");
            setLines([]);
            void qc.invalidateQueries({ queryKey: ["stock"] });
        } catch (e) {
            toast(errorMessage(e), "err");
        } finally {
            setBusy(false);
        }
    };
    const upload = async (file: File, confirm = false) => {
        setBusy(true);
        try {
            const fd = new FormData();
            fd.append("file", file);
            if (confirm) fd.append("confirm", "1");
            const r = await api.upload<{
                preview: boolean;
                okCount: number;
                errorCount: number;
                ok: never[];
                errors: never[];
                sales?: number;
                missing?: string[];
            }>("/stock/sales/import", fd);
            if (r.preview) setPreview({ file, ...r });
            else {
                toast(
                    `${r.sales} vendite registrate dal file${r.missing?.length ? ` · ${r.missing.length} senza scarico (ricetta senza porzioni)` : ""}`,
                );
                setPreview(null);
                void qc.invalidateQueries({ queryKey: ["stock"] });
            }
        } catch (e) {
            toast(errorMessage(e), "err");
        } finally {
            setBusy(false);
        }
    };
    const del = async (id: string) => {
        try {
            await api.del(`/stock/sales/${id}`);
            void qc.invalidateQueries({ queryKey: ["stock"] });
        } catch (e) {
            toast(errorMessage(e), "err");
        }
    };
    return (
        <div className="stack">
            <p className="small muted" style={{ margin: 0 }}>
                Per chi non usa le comande di Ricetta Quadra: registra quante
                porzioni hai venduto (a mano o con il file della cassa) e il
                magazzino si scarica con gli ingredienti delle ricette. Le
                comande inviate in cucina scaricano già da sole.
            </p>
            <div className="card">
                <div className="card-head">
                    <h2>Vendite del giorno a mano</h2>
                </div>
                <div className="card-body stack">
                    <Field label="Giorno">
                        <input
                            className="input"
                            type="date"
                            style={{ maxWidth: 200 }}
                            value={day}
                            max={today()}
                            onChange={(e) => setDay(e.target.value)}
                        />
                    </Field>
                    {lines.map((l, i) => (
                        <div
                            key={l.key}
                            className="row"
                            style={{ gap: 10, alignItems: "center" }}
                        >
                            <div className="grow">{l.label}</div>
                            <div style={{ width: 140 }}>
                                <NumberInput
                                    value={l.qty}
                                    onChange={(v) =>
                                        setLines((o) =>
                                            o.map((x, j) =>
                                                j === i ? { ...x, qty: v } : x,
                                            ),
                                        )
                                    }
                                    suffix="porz."
                                    ariaLabel={`Porzioni di ${l.label}`}
                                />
                            </div>
                            <button
                                className="btn sm ghost"
                                onClick={() =>
                                    setLines((o) => o.filter((_, j) => j !== i))
                                }
                                aria-label="Togli"
                            >
                                <Icon name="x" />
                            </button>
                        </div>
                    ))}
                    <AsyncPicker
                        queryKey="stock-sellables"
                        fetchOptions={sellableOptions}
                        value={null}
                        onSelect={(o) =>
                            !lines.some((l) => l.key === o.id) &&
                            setLines((x) => [
                                ...x,
                                { key: o.id, label: o.label, qty: null },
                            ])
                        }
                        placeholder="Aggiungi un piatto o un prodotto venduto…"
                        ariaLabel="Piatto venduto"
                    />
                    <div className="row" style={{ justifyContent: "flex-end" }}>
                        <button
                            className="btn primary"
                            disabled={
                                busy || !lines.some((l) => Number(l.qty) > 0)
                            }
                            onClick={() => void register()}
                        >
                            Registra le vendite
                        </button>
                    </div>
                    {sales.data?.data.length ? (
                        <div>
                            <div
                                className="small faint"
                                style={{ marginBottom: 4 }}
                            >
                                Già registrate per questo giorno
                            </div>
                            {sales.data.data.map((s) => (
                                <div
                                    key={s.id}
                                    className="row small"
                                    style={{
                                        gap: 8,
                                        padding: "4px 0",
                                        borderTop: "1px solid var(--border)",
                                    }}
                                >
                                    <span className="grow">
                                        {num(s.qty)} × {s.name}{" "}
                                        <span className="faint">
                                            (
                                            {s.source === "csv"
                                                ? "file della cassa"
                                                : "a mano"}
                                            )
                                        </span>
                                    </span>
                                    <button
                                        className="btn sm ghost"
                                        onClick={() => void del(s.id)}
                                        aria-label="Elimina vendita"
                                    >
                                        <Icon name="trash" />
                                    </button>
                                </div>
                            ))}
                        </div>
                    ) : null}
                </div>
            </div>
            <div className="card">
                <div className="card-head">
                    <h2>Dal file della cassa (CSV)</h2>
                </div>
                <div className="card-body stack">
                    <p className="small muted" style={{ margin: 0 }}>
                        Tre colonne: <strong>data</strong>,{" "}
                        <strong>piatto o prodotto</strong> (nome o codice della
                        ricetta, o nome nel menu), <strong>quantità</strong>.
                        Prima vedi l’anteprima, poi confermi.{" "}
                        <a className="link" href="/api/stock/sales/template">
                            Scarica il modello
                        </a>
                    </p>
                    <input
                        type="file"
                        accept=".csv,text/csv"
                        disabled={busy}
                        onChange={(e) => {
                            const f = e.target.files?.[0];
                            if (f) void upload(f);
                            e.target.value = "";
                        }}
                    />
                    {preview ? (
                        <div className="stack">
                            <div
                                className={`alert ${preview.errorCount ? "warn" : "ok"}`}
                            >
                                <div>
                                    <strong>
                                        {preview.okCount} righe riconosciute
                                    </strong>
                                    {preview.errorCount
                                        ? ` · ${preview.errorCount} non riconosciute (verranno saltate)`
                                        : ""}
                                </div>
                            </div>
                            {preview.errors.length ? (
                                <div className="small">
                                    {preview.errors.slice(0, 10).map((e) => (
                                        <div key={e.row}>
                                            Riga {e.row}: {e.error}{" "}
                                            <span className="faint">
                                                ({e.text})
                                            </span>
                                        </div>
                                    ))}
                                </div>
                            ) : null}
                            <div
                                className="row"
                                style={{ justifyContent: "flex-end", gap: 8 }}
                            >
                                <button
                                    className="btn"
                                    onClick={() => setPreview(null)}
                                >
                                    Annulla
                                </button>
                                <button
                                    className="btn primary"
                                    disabled={busy || !preview.okCount}
                                    onClick={() =>
                                        void upload(preview.file, true)
                                    }
                                >
                                    Registra {preview.okCount} vendite
                                </button>
                            </div>
                        </div>
                    ) : null}
                </div>
            </div>
        </div>
    );
}

/* ------------------------------------------------------------------ differenze */

function Differences() {
    const can = useCan();
    const first = today().slice(0, 8) + "01";
    const [from, setFrom] = useState(first);
    const [to, setTo] = useState(today());
    const q = useQuery({
        queryKey: ["stock", "diff", from, to],
        queryFn: () =>
            api.get<{
                data: Array<{
                    id: string;
                    name: string;
                    unit: string;
                    inventory: string;
                    waste: string;
                    value: string | null;
                }>;
                total: string | null;
            }>("/stock/differences", { from, to }),
    });
    return (
        <div className="stack">
            <div
                className="card card-pad row wrap"
                style={{ gap: 10, alignItems: "flex-end" }}
            >
                <Field label="Dal">
                    <input
                        className="input"
                        type="date"
                        value={from}
                        onChange={(e) => setFrom(e.target.value)}
                    />
                </Field>
                <Field label="Al">
                    <input
                        className="input"
                        type="date"
                        value={to}
                        onChange={(e) => setTo(e.target.value)}
                    />
                </Field>
                <div className="grow small muted">
                    Rettifiche da inventario (contato meno teorico) e sprechi
                    registrati: sono i consumi che le ricette e le vendite non
                    spiegano.
                </div>
                {can("costs.read") && q.data?.total != null ? (
                    <div className="card-pad" style={{ textAlign: "right" }}>
                        <div className="small faint">Totale</div>
                        <div
                            style={{
                                fontSize: 22,
                                fontWeight: 600,
                                color:
                                    Number(q.data.total) < 0
                                        ? "var(--err)"
                                        : undefined,
                            }}
                        >
                            {euro(q.data.total)}
                        </div>
                    </div>
                ) : null}
            </div>
            {q.isLoading ? (
                <Skeleton />
            ) : q.error ? (
                <ErrorBox error={q.error} />
            ) : !q.data?.data.length ? (
                <div className="card card-pad">
                    <Empty title="Nessuna differenza nel periodo">
                        Fai un inventario o segna gli sprechi per vedere qui
                        ammanchi ed eccedenze.
                    </Empty>
                </div>
            ) : (
                <div className="card" style={{ overflowX: "auto" }}>
                    <table className="table">
                        <thead>
                            <tr>
                                <th>Prodotto</th>
                                <th style={{ textAlign: "right" }}>
                                    Da inventario
                                </th>
                                <th style={{ textAlign: "right" }}>Sprechi</th>
                                {can("costs.read") ? (
                                    <th style={{ textAlign: "right" }}>
                                        Valore
                                    </th>
                                ) : null}
                            </tr>
                        </thead>
                        <tbody>
                            {q.data.data.map((r) => (
                                <tr key={r.id}>
                                    <td>{r.name}</td>
                                    <td style={{ textAlign: "right" }}>
                                        {Number(r.inventory)
                                            ? `${num(r.inventory)} ${UNIT_LABEL[r.unit]}`
                                            : "—"}
                                    </td>
                                    <td style={{ textAlign: "right" }}>
                                        {Number(r.waste)
                                            ? `${num(r.waste)} ${UNIT_LABEL[r.unit]}`
                                            : "—"}
                                    </td>
                                    {can("costs.read") ? (
                                        <td
                                            style={{
                                                textAlign: "right",
                                                color:
                                                    Number(r.value) < 0
                                                        ? "var(--err)"
                                                        : undefined,
                                            }}
                                        >
                                            {r.value != null
                                                ? euro(r.value)
                                                : ""}
                                        </td>
                                    ) : null}
                                </tr>
                            ))}
                        </tbody>
                    </table>
                </div>
            )}
        </div>
    );
}
