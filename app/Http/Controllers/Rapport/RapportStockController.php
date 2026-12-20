<?php

namespace App\Http\Controllers\Rapport;

use App\Http\Controllers\Controller;
use App\Models\Stock\{StockMouvement, StockDepot, InventaireStock};
use App\Models\Parametre\{Depot, TypeTarif};
use App\Services\{ServiceStockEntree, ServiceStockSortie};
use Illuminate\Http\Request;
use Carbon\Carbon;
use Illuminate\Support\Facades\DB;
use Maatwebsite\Excel\Facades\Excel;
use App\Exports\MouvementsStockExport;
use App\Models\Catalogue\Inventaire;
use Illuminate\Support\Facades\Log;
use PDF;

class RapportStockController extends Controller
{
    protected $serviceEntree;
    protected $serviceSortie;

    public function __construct(
        ServiceStockEntree $serviceEntree,
        ServiceStockSortie $serviceSortie
    ) {
        $this->serviceEntree = $serviceEntree;
        $this->serviceSortie = $serviceSortie;
    }

    public function index(Request $request)
    {
        $depots = Depot::all();
        $selectedDepot = $request->depot_id ?
            Depot::findOrFail($request->depot_id) :
            $depots->first();

        $stats = $this->getStats($selectedDepot->id);
        $stockDisponible = $this->getStockDisponible($selectedDepot->id);
        $mouvements = $this->getMouvements($request);
        $alertes = $this->getAlertesStock($selectedDepot->id);

        return view('admin.rapports.stock.index', compact(
            'depots',
            'selectedDepot',
            'stats',
            'stockDisponible',
            'mouvements',
            'alertes'
        ));
    }

    public function mouvementReport(Request $request)
    {
        $depots = Depot::all();
        $selectedDepot = $request->depot_id ?
            Depot::findOrFail($request->depot_id) :
            $depots->first();

        $stats = $this->getStats($selectedDepot->id);
        $mouvements = $this->getMouvements($request);
        $stockDisponible = $this->getStockDisponible($selectedDepot->id);

        return view('pages.rapports.stocks.mouvement', compact(
            'stats',
            'mouvements',
            'depots',
            'selectedDepot',
            'stockDisponible'
        ));
    }

    private function getStockDisponible(int $depotId)
    {
        return StockDepot::with(['article'])
            ->where('depot_id', $depotId)
            ->where('quantite_reelle', '>', 0)
            ->get()
            ->map(function ($stock) {
                return [
                    'article' => $stock->article,
                    'quantite_reelle' => $stock->quantite_reelle,
                    'quantite_disponible' => $stock->getQuantiteDisponibleAttribute(),
                    'quantite_reservee' => $stock->quantite_reservee,
                    'prix_moyen' => $stock->prix_moyen,
                    'valeur_stock' => $stock->getValeurStockAttribute(),
                    'dernier_mouvement' => $stock->date_dernier_mouvement,
                    'dernier_inventaire' => $stock->date_dernier_inventaire,
                    'en_alerte' => $stock->isEnAlerte(),
                    'seuil_minimum' => $stock->isStockMinimum(),
                    'seuil_maximum' => $stock->isStockMaximum(),
                ];
            });
    }

    /**Resumes des stocks par article */
    function resumeStocks(Request $request)
    {
        if ($request->depot_id) {
            $depot = Depot::find($request->depot_id);
        } else {
            $depot = Depot::find(1);
        }

        // date de filtre
        if ($request->date_ftr) {
            session()->put("date_ftr", Carbon::parse($request->date_ftr));
        } else {
            session()->forget("date_ftr");
        }

        $date_ftr = session()->get("date_ftr");
        $depots = Depot::all();

        return "En cours de développement......";

        // $stocks = StockDepot::with(["article", "depot", "uniteMesure"])
        //     ->get()
        //     ->groupBy('article_id')
        //     ->flatten();

        // return $stocks;

        // return view('pages.rapports.stocks.resume-stocks', compact('stocks', 'depot', "depots", "date_ftr"));
    }

    /**
     * Historiques des stocks
     */
    public function historiqueStocks(Request $request)
    {
        try {
            if ($request->depot_id) {
                $depot = Depot::find($request->depot_id);
            } else {
                $depot = Depot::find(1);
            }

            $stocks = StockDepot::with("article", "depot")
                ->where("depot_id", $depot->id)
                ->get();

            $articles = $stocks->pluck("article");

            $articles->map(function ($article) use ($depot) {
                $articleStocks = $article->stocks
                    ->where("depot_id", $depot->id);

                /**
                 * Stocks de l'article dans le depot $depot
                 **/
                $articleStocks
                    ->map(function ($stock) use ($article) {
                        $conversion = $this->serviceEntree
                            ->rechercherConversion(
                                $stock->unite_mesure_id,
                                $stock->article->unite_mesure_id,
                                $stock->article_id
                            );

                        // // Qte relle
                        $stock->quantite_reelle = $conversion ? $this->serviceEntree
                            ->convertirQuantite(
                                $stock->quantite_reelle,
                                $conversion,
                                $stock->unite_mesure_id,
                            ) : 00;

                        $stock->qantiteRequete = $stock->quantite_requete;

                        $stock->qteTotalVendu = $article->qteVendu($stock->depot_id);

                        /**Reste en stock */
                        $stock->resteStock = ($stock->quantite_reelle + $stock->qantiteRequete) - $stock->qteTotalVendu; //$article->reste($stock->depot_id);
                    });

                $article->qantiteRequete = $articleStocks->sum("qantiteRequete");
                Log::debug("qteRequete :", ["data" => $article->qantiteRequete]);

                $article->resteStock = $articleStocks->sum("resteStock");
                $article->qteTotalVendu = $articleStocks->sum("qteTotalVendu");
                $article->stockMesure = $articleStocks->first()->uniteMesure;

                $lastInventaire = $article->lastInventaireDetail($depot->id);

                $article->inventaire = $lastInventaire?->inventaire;

                // unite de mesure inventorié
                $article->inventUniteMesure = $lastInventaire?->stockDepot?->uniteMesure?->libelle_unite;

                // qte de depart
                $article->qteDepart = $lastInventaire?->qte_reel ?? 0;

                // inventaire date
                $article->inventaire_date = $lastInventaire?->inventaire?->created_at;

                // qte approvisionnement
                $article->qteAppro = ($article->stocks()?->firstWhere("depot_id", $depot->id)?->quantite_reelle ?? 0) - $article->qteDepart;

                //stock disponible
                $article->stockDisponible = $article->qteAppro > 0 ? $article->qteAppro + $article->qteDepart : $article->qteDepart;

                // unité du stock
                $article->unite_mesure = $articleStocks->first()?->uniteMesure?->libelle_unite;

                // Type tarif & prix unitaire
                $typeTarifId = 2; //tarif Hyper Grossiste
                $type_tarif = TypeTarif::firstWhere("id", $typeTarifId);

                $article->type_tarif = $type_tarif->libelle_type_tarif;
                $article->type_tarif_price = $article
                    ->tarifViaTypeIdPvId($typeTarifId, $depot->point_de_vente_id)?->prix ?? 0; //le price unitaire hypergrossiste de l'article

                // montant de l'article
                $article->montant = $article->resteStock
                    * $article->type_tarif_price;

                return $article;
            });

            $depots = Depot::all();
            $montantTotal = array_sum($articles->pluck("montant")->toArray());

            return view('pages.rapports.stocks.historique-stocks', compact('articles', 'depot', "depots", "montantTotal"));
        } catch (\Exception $e) {
            Log::debug("Une erreure est survenue lors du chargement du stock", ["error" => $e->getMessage(), "ligne" => $e->getLine()]);
            return back()->with("error", "Une erreure est survenue lors du chargement du stock :" . $e->getMessage());
        }
    }

    private function getStats(int $depotId)
    {
        $periode = Carbon::now()->startOfMonth();

        $mouvements = StockMouvement::where('depot_id', $depotId)
            ->whereMonth('date_mouvement', $periode->month)
            ->whereYear('date_mouvement', $periode->year)
            ->get();

        $entrees = $mouvements->where('type_mouvement', StockMouvement::TYPE_ENTREE);
        $sorties = $mouvements->where('type_mouvement', StockMouvement::TYPE_SORTIE);

        return [
            'entrees' => [
                'nombre' => $entrees->count(),
                'valeur' => $entrees->sum(function ($m) {
                    return $m->quantite * $m->prix_unitaire;
                })
            ],
            'sorties' => [
                'nombre' => $sorties->count(),
                'valeur' => $sorties->sum(function ($m) {
                    return $m->quantite * $m->prix_unitaire;
                })
            ],
            'stock_actuel' => [
                'articles' => StockDepot::where('depot_id', $depotId)
                    ->where('quantite_reelle', '>', 0)
                    ->count(),
                'valeur_totale' => StockDepot::where('depot_id', $depotId)
                    ->sum(DB::raw('quantite_reelle * prix_moyen'))
            ],
            'evolution_quotidienne' => $this->getEvolutionQuotidienne($depotId),
            'articles_critiques' => $this->getArticlesCritiques($depotId)
        ];
    }

    private function getEvolutionQuotidienne(int $depotId)
    {
        $debut = Carbon::now()->startOfMonth();
        $fin = Carbon::now();

        return StockMouvement::where('depot_id', $depotId)
            ->whereBetween('date_mouvement', [$debut, $fin])
            ->select(
                DB::raw('DATE(date_mouvement) as date'),
                DB::raw('SUM(CASE
                    WHEN type_mouvement = "' . StockMouvement::TYPE_ENTREE . '"
                    THEN quantite * prix_unitaire
                    ELSE -quantite * prix_unitaire
                END) as valeur_nette')
            )
            ->groupBy('date')
            ->orderBy('date')
            ->get();
    }

    private function getArticlesCritiques(int $depotId)
    {
        return StockDepot::with('article')
            ->where('depot_id', $depotId)
            ->where(function ($query) {
                $query->whereColumn('quantite_reelle', '<=', 'seuil_alerte')
                    ->orWhereColumn('quantite_reelle', '<=', 'stock_minimum');
            })
            ->get()
            ->map(function ($stock) {
                return [
                    'article' => $stock->article,
                    'stock_actuel' => $stock->quantite_reelle,
                    'seuil_alerte' => $stock->seuil_alerte,
                    'stock_minimum' => $stock->stock_minimum,
                    'dernier_mouvement' => $stock->date_dernier_mouvement
                ];
            });
    }

    private function getAlertesStock(int $depotId)
    {
        return StockDepot::with('article')
            ->where('depot_id', $depotId)
            ->where(function ($query) {
                $query->where('quantite_reelle', '<=', DB::raw('seuil_alerte'))
                    ->orWhere('quantite_reelle', '<=', DB::raw('stock_minimum'))
                    ->orWhere('quantite_reelle', '>=', DB::raw('stock_maximum'));
            })
            ->get()
            ->map(function ($stock) {
                return [
                    'article' => $stock->article,
                    'type_alerte' => $this->determinerTypeAlerte($stock),
                    'quantite_actuelle' => $stock->quantite_reelle,
                    'seuil_reference' => $this->getSeuilReference($stock)
                ];
            });
    }

    private function determinerTypeAlerte(StockDepot $stock): string
    {
        if ($stock->isEnAlerte()) return 'ALERTE';
        if ($stock->isStockMinimum()) return 'MINIMUM';
        if ($stock->isStockMaximum()) return 'MAXIMUM';
        return 'NORMAL';
    }

    private function getSeuilReference(StockDepot $stock): float
    {
        if ($stock->isEnAlerte()) return $stock->seuil_alerte;
        if ($stock->isStockMinimum()) return $stock->stock_minimum;
        if ($stock->isStockMaximum()) return $stock->stock_maximum;
        return 0;
    }

    private function getMouvements(Request $request)
    {
        $query = StockMouvement::with(['article', 'depot', 'uniteMesure', 'user', "livraison.facture"])
            // ->whereNull("inventaire_id") //seuls les stocks nont inventoriés sont considéres
            ->orderByDesc("id");

        if ($request->filled('depot_id')) {
            $query->where('depot_id', $request->depot_id);
        }

        if ($request->filled('statut_id')) {
            $query->where('type_mouvement', $request->statut_id);
        }

        if ($request->filled('article_id')) {
            $query->where('article_id', $request->article_id);
        }

        if ($request->filled('type_mouvement')) {
            $query->where('type_mouvement', $request->type_mouvement);
        }

        if (!$request->filled('date_debut') && !$request->filled('date_fin')) {
            // $dernierInventaire = Inventaire::query()
            //     ->when($request->filled('depot_id'), function ($inventoryQuery) use ($request) {
            //         $inventoryQuery->whereIn('depot_ids', [$request->depot_id]);
            //     })
            //     ->latest()
            //     ->first();

            $dernierInventaire = Inventaire::query()
                ->latest()
                ->get()
                ->first(function (Inventaire $inventaire) use ($request) {
                    $depotIds = json_decode($inventaire->depot_ids, true) ?: [];

                    return in_array(
                        (int) $request->depot_id,
                        array_map('intval', $depotIds),
                        true
                    );
                });

            if ($dernierInventaire) {
                $query->whereDate('date_mouvement', '>=', $dernierInventaire->created_at);
            }
        }

        if ($request->filled('date_debut')) {
            $query->whereDate('date_mouvement', '>=', $request->date_debut);
        }

        if ($request->filled('date_fin')) {
            $query->whereDate('date_mouvement', '<=', $request->date_fin);
        }

        return $query
            ->get()
            ->transform((function ($mouvement) {
                $mouvement->stock_depot_updated_at = StockDepot::where('article_id', $mouvement->article_id)
                    ->where('depot_id', $mouvement->depot_id)
                    ->value('updated_at');

                $mouvement->client_name = $mouvement->document_type === 'LIVRAISON_CLIENT' ?
                    $mouvement->livraison?->facture?->client?->raison_sociale : "---";

                $mouvement->fournisseur_name = $mouvement->document_type === 'BON_LIVRAISON_FOURNISSEUR' ?
                    $mouvement->livraison?->facture?->fournisseur?->raison_sociale : "---";

                $mouvement->montant = $mouvement->document_type === 'LIVRAISON_CLIENT'
                    ? ($mouvement->livraison?->facture?->montant_ttc ?? 0)
                    : ($mouvement->livraison?->facture?->montant_ht ?? 0);

                return $mouvement;
            }));
    }

    public function export(Request $request)
    {
        try {
            $stockDisponible = $this->getStockDisponible($request->depot_id);
            return Excel::download(
                new MouvementsStockExport($stockDisponible),
                'stock_disponible_' . date('Y-m-d') . '.xlsx'
            );
        } catch (\Exception $e) {
            return back()->with('error', 'Erreur lors de l\'export: ' . $e->getMessage());
        }
    }

    public function print(Request $request)
    {
        try {
            $depot = Depot::findOrFail($request->depot_id);
            $stockDisponible = $this->getStockDisponible($depot->id);
            $stats = $this->getStats($depot->id);
            $alertes = $this->getAlertesStock($depot->id);

            $pdf = PDF::loadView('admin.rapports.stock.print', compact(
                'depot',
                'stockDisponible',
                'stats',
                'alertes'
            ));

            return $pdf->download('rapport_stock_' . $depot->id . '_' . date('Y-m-d') . '.pdf');
        } catch (\Exception $e) {
            return back()->with('error', 'Erreur lors de l\'impression: ' . $e->getMessage());
        }
    }

    public function changeDepot__(Request $request)
    {
        $request->validate([
            'depot_id' => 'required|exists:depots,id'
        ]);

        $selectedDepot = Depot::findOrFail($request->depot_id);
        $stats = $this->getStats($selectedDepot->id);
        $stockDisponible = $this->getStockDisponible($selectedDepot->id);
        $mouvements = $this->getMouvements($request);
        $alertes = $this->getAlertesStock($selectedDepot->id);

        return view('pages.rapports.stocks.mouvement', compact(
            'selectedDepot',
            'stats',
            'stockDisponible',
            'mouvements',
            'alertes'
        ));
    }

    public function rapportStockDisponible(Request $request)
    {
        $depots = Depot::actif()->get();
        $selectedDepot = $request->depot_id ?
            Depot::findOrFail($request->depot_id) :
            $depots->first();

        $stocks = StockDepot::with(['article.uniteMesure', 'depot'])
            ->where('depot_id', $selectedDepot->id)
            // ->where('quantite_reelle', '>', 0)
            ->get()
            ->map(function ($stock) {
                $conversion = $this->serviceEntree
                    ->rechercherConversion(
                        $stock->unite_mesure_id,
                        $stock->article->unite_mesure_id,
                        $stock->article_id
                    );
                /**Qte de Base */
                $qantiteBase = $conversion ? $this->serviceEntree
                    ->convertirQuantite(
                        $stock->quantite_reelle,
                        $conversion,
                        $stock->unite_mesure_id
                    ) : 00;

                /**Qte de requete */
                $stock->qantiteRequete = $stock->quantite_requete;

                /**Qte Vendue */
                $qteTotalVendu = $stock->article->qteVendu($stock->depot_id);

                $qteAllVendue = ($qantiteBase + $stock->qantiteRequete) - $stock->article->qteVendu($stock->depot_id, true);

                $resteStock = ($qantiteBase + $stock->qantiteRequete) - $qteTotalVendu;

                $resteStockReel = ($qantiteBase + $stock->qantiteRequete) - $stock->article->getQteReelleVendue($stock->depot_id);

                return [
                    'article' => [
                        'code' => $stock->article->code_article,
                        'designation' => $stock->article->designation,
                        'unite' => $stock->article->uniteMesure?->libelle_unite,
                    ],
                    'unite_stock' => $stock->uniteMesure?->libelle_unite,
                    'depot' => $stock->depot->libelle_depot,
                    'quantite_reelle' => $qantiteBase,
                    'quantite_requete' => $stock->qantiteRequete,
                    'quantite_disponible_after_vente' => $qteAllVendue,
                    'quantite_disponible' => $resteStock,
                    'quantite_reelle_disponible' => $resteStockReel,
                    'quantite_reservee' => $stock->quantite_reservee,
                    'prix_moyen' => $stock->prix_moyen,
                    'valeur_stock' => $stock->valeur_stock,
                    'statut' => $stock->isEnAlerte() ? 'Alerte' : ($stock->isStockMinimum() ? 'Minimum' : ($stock->isStockMaximum() ? 'Maximum' : 'Normal'))
                ];
            });

        if ($request->wantsJson()) {
            return response()->json([
                'depots' => $depots,
                'selected_depot' => $selectedDepot,
                'stocks' => $stocks
            ]);
        }

        return view('pages.rapports.stocks.stock-dispo', compact('depots', 'selectedDepot', 'stocks'));
    }

    public function changeDepot(Request $request)
    {
        $request->validate(['depot_id' => 'required|exists:depots,id']);

        $depot = Depot::findOrFail($request->depot_id);

        if ($request->wantsJson()) {
            return response()->json([
                'depot' => $depot,
                'stocks' => $this->getStockData($depot->id)
            ]);
        }

        return redirect()->route('rapports.stock-dispo', ['depot_id' => $depot->id]);
    }

    private function getStockData($depotId)
    {
        return StockDepot::with(['article.uniteMesure', 'depot'])
            ->where('depot_id', $depotId)
            ->where('quantite_reelle', '>', 0)
            ->get()
            ->map(function ($stock) {
                return [
                    'article' => [
                        'code' => $stock->article->code_article,
                        'designation' => $stock->article->designation,
                        'unite' => $stock->article->uniteMesure?->libelle_unite
                    ],
                    'quantite_reelle' => $stock->quantite_reelle,
                    'quantite_disponible' => $stock->quantite_disponible,
                    'quantite_reservee' => $stock->quantite_reservee,
                    'prix_moyen' => $stock->prix_moyen,
                    'valeur_stock' => $stock->valeur_stock,
                    'statut' => $stock->isEnAlerte() ? 'Alerte' : ($stock->isStockMinimum() ? 'Minimum' : ($stock->isStockMaximum() ? 'Maximum' : 'Normal'))
                ];
            });
    }
}
