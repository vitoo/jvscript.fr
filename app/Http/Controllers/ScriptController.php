<?php

namespace App\Http\Controllers;

use App;
use App\Helpers\ParsedownExtended;
use App\Http\Requests\StoreScript;
use App\Http\Requests\UpdateScriptRequest;
use App\Lib\IpReputation;
use App\Model\History;
use App\Model\Script;
use App\Model\User;
use App\Notifications\notifyStatus;
use Auth;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Storage;

class ScriptController extends Controller
{
    // _TODO : retenir le filtre/sort en session/cookie utilisateur
    // _TODO : Event create / update : move code

    protected $model;

    protected $modelName;

    public function __construct()
    {
        parent::__construct();
        $this->model = new Script;
        $this->modelName = 'script';
    }

    /**
     * Store a script in db
     */
    public function storeScript(StoreScript $request)
    {
        $user = Auth::user();
        $script = Script::create($request->all());
        $script->slug = $this->slugify($script->name);

        if ($request->input('is_autor') == 'on') {
            $script->user_id = $user->id; // owner du script
            $script->autor = $user->name;
        }
        $script->poster_user_id = $user->id;

        // store photo_file or photo_url  storage
        if ($request->file('photo_file')) {
            $this->lib->storeImage($script, $request->file('photo_file'));
        } elseif ($request->filled('photo_url')) {
            $file = @file_get_contents($request->input('photo_url'));
            $this->lib->storeImage($script, $file);
        }

        $script->save();

        $message = 'Nouveau script posté sur le site : '.route('script.show', ['slug' => $script->slug]);
        $this->lib->sendDiscord($message, $this->discord_url);
        if (! App::environment('testing', 'local')) {
            \Mail::raw($message, function ($message) {
                $message->to(config('mail.admin_email'))->subject('Nouveau script');
            });
        }

        return redirect(route('script.show', ['slug' => $script->slug]))->with('message', "Merci d'avoir poster un script mon khey.");
    }

    /**
     * admin or owner
     */
    public function updateScript(UpdateScriptRequest $request, $slug)
    {
        $script = Script::where('slug', $slug)->firstOrFail();
        $this->lib->ownerOradminOrFail($script->user_id, $script->poster_user_id);
        // update only this fields
        $toUpdate = ['name', 'autor', 'description', 'js_url', 'repo_url', 'don_url', 'website_url', 'topic_url', 'version'];
        if (Auth::user()->isAdmin()) {
            array_push($toUpdate, 'user_id', 'sensibility', 'pinned');
            if ($request->input('user_id') == '') {
                $request->merge(['user_id' => null]);
            } else {
                // force username of owner
                $request->merge(['autor' => User::find($request->input('user_id'))->name]);
            }
            if ($request->input('pinned')) {
                $request->merge(['pinned' => true]);
            } else {
                $request->merge(['pinned' => false]);
            }
        }

        if ($script->name != $request->input('name')) {
            $slug = $script->slug = $this->slugify($request->input('name'));
        }

        $script->fill($request->only($toUpdate));
        if ($request->filled('last_update')) {
            $script->last_update = \Carbon\Carbon::createFromFormat('d/m/Y', $request->input('last_update'));
        }

        if ($request->file('photo_file')) {
            $this->lib->storeImage($script, $request->file('photo_file'));
        } elseif ($request->filled('photo_url')) {
            $file = @file_get_contents($request->input('photo_url'));
            $this->lib->storeImage($script, $file);
        }

        $script->save();

        if ($script->wasChanged('js_url')) {
            $this->checkUpdateAfterResponse($script);
        }

        return redirect(route('script.show', ['slug' => $slug]));
    }

    public function validateItem($slug)
    {
        $item = $this->model::where('slug', $slug)->firstOrFail();
        $this->lib->adminOrFail();

        if ($item->status != 1) {
            $item->status = 1;
            $item->save();
            if ($item->poster_user_id != null) {
                $item->poster_user()->first()->notify(new notifyStatus($item));
            }
            $this->checkUpdateAfterResponse($item);
        }

        return redirect(route($this->modelName.'.show', ['slug' => $slug]));
    }

    /**
     * Récupère tout de suite la date de MAJ et la version d'un script (nouvelle URL, script tout juste validé)
     * au lieu d'attendre le passage horaire de get-script-update. Lancé après l'envoi de la réponse :
     * l'utilisateur n'attend pas les appels à GitHub / Greasyfork.
     */
    protected function checkUpdateAfterResponse(Script $item): void
    {
        // la commande ne gère que les scripts validés (pas les skins)
        if ($this->modelName !== 'script' || $item->status != 1) {
            return;
        }

        $slug = $item->slug;
        defer(fn () => rescue(fn () => Artisan::call('get-script-update', ['--slug' => $slug])));
    }

    public function refuse($slug)
    {
        $item = $this->model::where('slug', $slug)->firstOrFail();
        $this->lib->adminOrFail();

        if ($item->status != 2) {
            $item->status = 2;
            $item->save();
            if ($item->poster_user_id != null) {
                $item->poster_user()->first()->notify(new notifyStatus($item));
            }
        }

        return redirect(route($this->modelName.'.show', ['slug' => $slug]));
    }

    /**
     * IP du visiteur : le site est derrière Cloudflare, qui fournit l'IP réelle dans CF-Connecting-IP
     * (contrairement à X-Forwarded-For, que le client peut remplir lui-même).
     */
    protected function clientIp(Request $request): string
    {
        return $request->header('CF-Connecting-IP') ?? $request->ip();
    }

    /**
     * Compte une installation : une seule fois par IP, et seulement pour une IP d'utilisateur (pas VPN ni serveur)
     */
    protected function countInstall(Script $item, string $ip, IpReputation $ipReputation): void
    {
        $what = $this->modelName.'_'.$item->slug;
        $alreadyCounted = History::where(['ip' => $ip, 'what' => $what, 'action' => 'install'])->exists();
        if ($alreadyCounted || ! $ipReputation->isRealUser($ip)) {
            return;
        }

        History::create(['ip' => $ip, 'what' => $what, 'action' => 'install']);
        $item->increment('install_count');
    }

    /**
     * Install : redirect, then count once the response has been sent (the IP check calls an external API)
     */
    public function install($slug, Request $request, IpReputation $ipReputation)
    {
        $item = $this->model::where('slug', $slug)->firstOrFail();
        $ip = $this->clientIp($request);
        defer(fn () => rescue(fn () => $this->countInstall($item, $ip, $ipReputation)));

        return "<html>
        <head><meta http-equiv='refresh' content='0;url=$item->url'>
            <style>body, a { color: #ccc; 
            background-color: #1E1E1F; font-size:30px}</style>
        </head>
        <body>         
            <script>setTimeout(function(){window.close();}, 3000);</script>
            <a href='$item->url'>Installation du script $item->name ...</a>
        </body></html>";
    }

    /**
     * Note & redirect
     */
    public function note($slug, $note, Request $request)
    {
        $note = intval($note);
        if ($note > 0 && $note <= 5) {
            $item = $this->model::where('slug', $slug)->firstOrFail();
            $ip = $this->clientIp($request);
            // if no history note_count +1
            $history = History::where(['ip' => $ip, 'what' => $this->modelName.'_'.$slug, 'action' => 'note']);
            if ($history->count() == 0) {
                History::create(['ip' => $ip, 'what' => $this->modelName.'_'.$slug, 'action' => 'note']);
                $item->note = ($item->note * $item->note_count + $note) / ($item->note_count + 1);
                $item->note_count++;
                $item->save();
            }
        }

        return redirect(route($this->modelName.'.show', $slug));
    }

    public function delete($slug)
    {
        $item = $this->model::where('slug', $slug)->firstOrFail();
        $this->lib->ownerOradminOrFail($item->user_id, $item->poster_user_id);
        $item->comments()->delete();
        // suprimes les images
        if ($item->photoShortLink()) {
            Storage::delete('public/images/'.$item->photoShortLink());
            Storage::delete('public/images/small-'.$item->photoShortLink());
        }
        $item->delete();
        $message = "[delete $this->modelName] $this->modelName supprimé par ".Auth::user()->name." : $item->name | $item->slug ";
        $this->lib->sendDiscord($message, $this->discord_url);
        if (Auth::user()->isAdmin()) {
            return redirect(route('admin_index'));
        }

        return redirect(route('index'));
    }

    public function slugify($name)
    {
        $slug = \Illuminate\Support\Str::slug($name);
        $i = 1;
        $baseSlug = $slug;
        while ($this->model::where('slug', $slug)->count() > 0) {
            $slug = $baseSlug.'-'.$i++;
        }

        return $slug;
    }

    /**
     * ============
     * Views bellow
     * ============
     */
    public function show($slug)
    {
        $item = $this->model::where('slug', $slug)->firstOrFail();
        $comments = $item->comments()->orderBy('created_at', 'desc')->paginate(10);
        // si pas validé, on affiche seulement si admin/owner
        if (! $item->isValidated() && $this->lib->ownerOradminOrFail($item->user_id, $item->poster_user_id)) {
            abort(404);
        }
        $Parsedown = new ParsedownExtended;
        $Parsedown->setMarkupEscaped(true);
        $item->description = $Parsedown->text($item->description);

        return view($this->modelName.'.show', [$this->modelName => $item, 'comments' => $comments]);
    }

    public function edit($slug)
    {
        $item = $this->model::where('slug', $slug)->firstOrFail();
        $this->lib->ownerOradminOrFail($item->user_id, $item->poster_user_id);

        return view($this->modelName.'.edit', [$this->modelName => $item]);
    }

    public function crawlInfo()
    {
        $this->lib->adminOrFail();
        $this->lib->crawlInfo();
    }
}
