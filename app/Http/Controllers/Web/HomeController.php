<?php

namespace App\Http\Controllers\Web;

use Illuminate\Support\Facades\Cookie;
use App\Http\Controllers\Controller;
use App\Models\Web\CallToAction;
use App\Models\Web\Testimonial;
use Illuminate\Http\Request;
use App\Models\Web\AboutUs;
use App\Models\Web\Feature;
use App\Models\Web\Slider;
use App\Models\Web\WelcomeMessage;
use App\Models\Web\News;
use App\Models\Language;
use App\Models\Project;
use App\Models\LeadershipTeam;
use App\Models\Accreditation;
use App\Models\HistoryTimeline;
use App\Models\SupportService;
use App\Models\AdmissionDate;
use App\Models\Faculty;
use App\Models\Program;
use App\Models\Web\Faq;
use App\Models\Web\Announcement;

class HomeController extends Controller
{   
    /**
     * Display a listing of the resource.
     */
    public function index()
    {
        // Sliders
        $data['sliders'] = Slider::where('language_id', Language::version()->id)
                            ->where('status', '1')
                            ->orderBy('id', 'asc')
                            ->get();

        // Features
        $data['features'] = Feature::where('language_id', Language::version()->id)
                            ->where('status', '1')
                            ->orderBy('id', 'asc')
                            ->get();

        // Welcome Message
        $data['welcomeMessage'] = WelcomeMessage::where('language_id', Language::version()->id)
                            ->where('status', '1')
                            ->orderBy('sort_order', 'asc')
                            ->first();

        // About Us
        $data['about'] = AboutUs::where('language_id', Language::version()->id)
                            ->where('status', '1')
                            ->first();

        // Call To Action
        $data['callToAction'] = CallToAction::where('language_id', Language::version()->id)
                            ->where('status', '1')
                            ->first();

        // Testimonials                                
        $data['testimonials'] = Testimonial::where('language_id', Language::version()->id)
                            ->where('status', '1')
                            ->orderBy('id', 'desc')
                            ->get();

        // News
        $data['newses'] = News::where('language_id', Language::version()->id)
                            ->where('status', '1')
                            ->orderBy('date', 'desc')
                            ->paginate(6);

        // Announcements (active for today and language)
        $today = now()->toDateString();
        $data['announcements'] = Announcement::where('status', 1)
            ->where(function($q) use ($today){
                $q->whereNull('start_date')->orWhere('start_date', '<=', $today);
            })
            ->where(function($q) use ($today){
                $q->whereNull('end_date')->orWhere('end_date', '>=', $today);
            })
            ->where(function($q){
                $q->where('language_id', Language::version()->id)->orWhereNull('language_id');
            })
            ->orderByDesc('start_date')
            ->get();

        // Featured Resources (Student Guide, Calendarium)
        $data['featured_resources'] = \App\Models\Web\Resource::where('language_id', Language::version()->id)
            ->where('status', 1)
            ->whereIn('category', ['student_guide', 'calendarium'])
            ->orderBy('sort_order', 'asc')
            ->take(4)
            ->get();


        return view('web2.index', $data);
    }

    /**
     * Show the application dashboard.
     *
     * @return \Illuminate\Contracts\Support\Renderable
     */
    public function setCookie(Request $request) {
        //
        if(Cookie::get('sidebar') != 'navbar-collapsed'){
            Cookie::queue(Cookie::make('sidebar', 'navbar-collapsed', 60*60*24*365));
        }
        else{
            Cookie::queue(Cookie::make('sidebar', 'navbar-expeded', 60*60*24*365));
        }

        return response()->json(['data'=> Cookie::get('sidebar')]);
    }

    /**
     * Display About page
     */
    public function about()
    {
        $data['about'] = AboutUs::where('language_id', Language::version()->id)
                            ->where('status', '1')
                            ->first();
        
        $data['leadership'] = LeadershipTeam::where('status', '1')
                            ->orderBy('sort_order', 'asc')
                            ->get();
        
        $data['timeline'] = HistoryTimeline::where('status', '1')
                            ->orderBy('sort_order', 'asc')
                            ->get();
        
        $data['accreditations'] = Accreditation::where('status', '1')
                            ->orderBy('sort_order', 'asc')
                            ->get();

        return view('web2.about', $data);
    }

    /**
     * Display Programs page
     */
    public function programs(Request $request)
    {
        $query = Program::where('status', '1');

        // Filter by faculty
        if ($request->has('faculty') && $request->faculty != '') {
            $query->where('faculty_id', $request->faculty);
        }

        // Search: every word must be in the programme's name or its faculty's
        foreach (self::words($request->query('q')) as $word) {
            $query->where(fn ($q) => $q->where('title', 'like', $word)
                ->orWhereHas('faculty', fn ($f) => $f->where('title', 'like', $word)));
        }

        $data['programs'] = $query->with('faculty')
                            ->orderBy('title', 'asc')
                            ->paginate(60);
        
        $data['faculties'] = Faculty::where('status', '1')
                            ->orderBy('title', 'asc')
                            ->get();

        return view('web2.programs', $data);
    }

    /** What was typed in a search, as LIKE patterns: at most five words. */
    private static function words($typed): array
    {
        $words = preg_split('/[\s,]+/u', is_string($typed) ? trim(mb_substr($typed, 0, 100)) : '', -1, PREG_SPLIT_NO_EMPTY) ?: [];

        return array_map(fn ($w) => '%' . addcslashes($w, '%_\\') . '%', array_slice($words, 0, 5));
    }

    /**
     * The search in the website's header: a short list of public pages.
     */
    public function search(Request $request)
    {
        $words = self::words($request->query('q'));
        if (!$words || mb_strlen(trim($request->query('q'))) < 2) {
            return response()->json([]);
        }

        $find = function ($query, string $column = 'title', int $most = 5) use ($words) {
            foreach ($words as $word) {
                $query->where($column, 'like', $word);
            }

            return $query->limit($most)->get();
        };
        $front = \App\Support\Front::class;
        $found = [];
        $add = function (string $type, ?string $title, string $url) use (&$found) {
            $found[] = ['type' => $type, 'title' => (string) $title, 'url' => $url];
        };

        // The website's own pages answer to the words people use for them
        $pages = [
            [__('How to apply'), '/admissions', 'admission admissions apply application requirements dates forms concours entrance'],
            [__('Programmes'), '/programs', 'programme programmes program programs course courses study hnd degree bachelor'],
            [__('Faculties and schools'), '/faculties', 'faculty faculties school schools department'],
            [__('Questions and answers'), '/faq', 'faq question questions help fees'],
            [__('Documents'), '/downloads', 'document documents download downloads calendar guide form'],
            [__('Life on campus'), '/campus-life', 'campus life hostel chaplaincy clubs services'],
            [__('Pictures'), '/gallery', 'picture pictures photo photos gallery'],
            [__('About'), '/about', 'about history vision mission leadership contact'],
            [__('Research'), '/projects', 'research project projects'],
            [__('Student portal'), '/student/login', 'student portal login results fees sign'],
            [__('Staff portal'), '/admin/login', 'staff portal login lecturer sign'],
        ];
        $typed = mb_strtolower(trim($request->query('q')));
        foreach ($pages as [$title, $to, $means]) {
            if (str_contains(' ' . $means . ' ' . mb_strtolower($title), ' ' . $typed)) {
                $add(__('Page'), $title, url($to));
            }
        }
        $found = array_slice($found, 0, 3);

        foreach ($find(Program::where('status', '1')->whereNotNull('slug')->orderBy('title'), 'title', 8) as $p) {
            $name = $front::programme($p);
            $add(__('Programme'), $name['name'] . ($name['level'] ? ' (' . $name['level'] . ')' : ''), url('/programs/' . $p->slug));
        }
        foreach ($find(Faculty::where('status', '1')->whereNotNull('slug')->orderBy('title')) as $f) {
            $add(__('Faculty'), $front::tidy($f->title), url('/faculties/' . $f->slug));
        }
        foreach ($find(News::where('status', '1')->orderByDesc('date')) as $n) {
            $add(__('News'), $front::tidy($n->title), route('news.single', ['id' => $n->id, 'slug' => $n->slug]));
        }
        foreach ($find(\App\Models\Web\WebEvent::where('status', '1')->orderByDesc('date')) as $e) {
            $add(__('Event'), $front::tidy($e->title), route('event.single', ['id' => $e->id, 'slug' => $e->slug]));
        }
        foreach ($find(Faq::where('status', '1'), 'title', 3) as $q) {
            $add(__('Question'), $q->title, url('/faq'));
        }

        return response()->json(array_slice($found, 0, 20));
    }

    /**
     * Display single program detail page
     */
    public function programDetail($slug)
    {
        $data['program'] = Program::where('slug', $slug)
                            ->where('status', '1')
                            ->with('faculty')
                            ->firstOrFail();

        return view('web2.program-single', $data);
    }

    /**
     * Display Faculties page
     */
    public function faculties()
    {
        $data['faculties'] = Faculty::where('status', '1')
                            ->withCount(['programs' => fn ($q) => $q->where('status', '1')])
                            ->orderBy('title', 'asc')
                            ->get();

        return view('web2.faculties', $data);
    }

    /**
     * Display single faculty detail page
     */
    public function facultyDetail($slug)
    {
        $data['faculty'] = Faculty::where('slug', $slug)
                            ->where('status', '1')
                            ->with(['programs' => fn ($q) => $q->where('status', '1')->orderBy('title')])
                            ->firstOrFail();

        return view('web2.faculty-single', $data);
    }

    /**
     * Display Admissions page
     */
    public function admissions()
    {
        $data['admission_dates'] = AdmissionDate::where('status', '1')
                            ->orderBy('sort_order', 'asc')
                            ->orderBy('event_date', 'asc')
                            ->get();

        // Faqs
        $data['faqs'] = Faq::where('language_id', Language::version()->id)
                            ->where('status', '1')
                            ->orderBy('id', 'asc')
                            ->get();

        // Resources for downloads (Student Guide, Calendarium, Forms)
        $data['download_resources'] = \App\Models\Web\Resource::where('language_id', Language::version()->id)
                            ->where('status', 1)
                            ->whereIn('category', ['student_guide', 'calendarium', 'forms', 'academic'])
                            ->orderBy('sort_order', 'asc')
                            ->get();

        return view('web2.admissions', $data);
    }

    /**
     * Display Projects page
     */
    public function projects(Request $request)
    {
        $query = Project::where('is_active', '1');

        // Filter by faculty
        if ($request->has('faculty') && $request->faculty != '') {
            $query->where('faculty_id', $request->faculty);
        }

        // Filter by theme
        if ($request->has('theme') && $request->theme != '') {
            $query->where('theme', $request->theme);
        }

        // Filter by status
        if ($request->has('status') && $request->status != '') {
            $query->where('status', $request->status);
        }

        $data['projects'] = $query->with('faculty')
                            ->orderBy('featured', 'desc')
                            ->orderBy('created_at', 'desc')
                            ->paginate(9);
        
        $data['faculties'] = Faculty::where('status', '1')
                            ->orderBy('title', 'asc')
                            ->get();
        
        // Get unique themes
        $data['themes'] = Project::where('is_active', '1')
                            ->whereNotNull('theme')
                            ->distinct()
                            ->pluck('theme');

        return view('web2.projects', $data);
    }

    /**
     * Display single Project page
     */
    public function projectDetail($id)
    {
        $data['project'] = Project::where('is_active', '1')
                            ->with('faculty')
                            ->findOrFail($id);
        
        // Related projects
        $data['related'] = Project::where('is_active', '1')
                            ->where('id', '!=', $id)
                            ->where(function($query) use ($data) {
                                $query->where('faculty_id', $data['project']->faculty_id)
                                      ->orWhere('theme', $data['project']->theme);
                            })
                            ->limit(3)
                            ->get();

        return view('web2.project-detail', $data);
    }

    /**
     * Display Campus Life page
     */
    public function campusLife()
    {
        $data['services'] = SupportService::where('status', '1')
                            ->orderBy('sort_order', 'asc')
                            ->get();

        // Resources for students (handbooks, policies, etc.)
        $data['student_resources'] = \App\Models\Web\Resource::where('language_id', Language::version()->id)
                            ->where('status', 1)
                            ->whereIn('category', ['student_guide', 'handbook', 'policies'])
                            ->orderBy('sort_order', 'asc')
                            ->take(6)
                            ->get();

        return view('web2.campus-life', $data);
    }
}
