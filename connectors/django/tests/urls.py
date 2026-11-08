import gzip
from django.http import HttpResponse, JsonResponse, StreamingHttpResponse
from django.middleware.csrf import get_token
from django.urls import include, path


HTML = '''<!doctype html><html lang="en"><head><title>Original page title</title>
<meta name="description" content="Original page description">
<link rel="canonical" href="https://example.test/">
<script type="application/ld+json">{"@context":"https://schema.org","@type":"Organization","name":"Native business"}</script>
<script>window.example = "</head><main>literal in script</main>";</script>
</head><body><header id="site-header">Native header</header><main>
<form method="post" action="/submit/"><input name="csrfmiddlewaretoken" value="UNCHANGED_CSRF">
<input name="email" value="native@example.test"><button>Send</button></form>
<a href="https://example.test/broken">Broken link</a>
</main><footer>Native footer</footer></body></html>'''


def page(request):
    return HttpResponse(HTML)


def form(request):
    if request.method == "POST":
        return HttpResponse("submitted:" + request.POST.get("name", ""))
    token = get_token(request)
    return HttpResponse('<html><head><title>Contact us</title></head><body><form method="post">'
                        '<input type="hidden" name="csrfmiddlewaretoken" value="' + token + '">'
                        '<input name="name"><button>Submit</button></form></body></html>')


def private(request):
    return HttpResponse(HTML, headers={"Cache-Control": "private, max-age=0"})


def noindex(request):
    return HttpResponse(HTML, headers={"X-Robots-Tag": "noindex, nofollow"})


def cookie(request):
    response = HttpResponse(HTML)
    response.set_cookie("visitor", "private-value", httponly=True)
    return response


def stream(request):
    return StreamingHttpResponse(iter([HTML]), content_type="text/html")


def compressed(request):
    return HttpResponse(gzip.compress(HTML.encode()), content_type="text/html", headers={"Content-Encoding": "gzip"})


urlpatterns = [
    path("", page),
    path("public/", page),
    path("contact/", form),
    path("submit/", form),
    path("private/", private),
    path("noindex/", noindex),
    path("cookie/", cookie),
    path("stream/", stream),
    path("compressed/", compressed),
    path("json/", lambda request: JsonResponse({"title": "Original JSON"})),
    path("admin/", page),
    path("checkout/", page),
    path("guides/", include("tourfecto_connector.urls")),
]
