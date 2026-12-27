@verbatim
## Bladestan signatures

Every Blade template that receives data declares a signature so PHPStan can
analyse it. Without one, every variable reads as `mixed` and every access is an
error.

- Put one `@bladestan-signature` docblock at the top of the template, before any
  markup or `@extends`:

      @php
      /**
       * @bladestan-signature
       * @var \App\Models\User $user
       * @var ?\App\Models\Post $post
       */
      @endphp

- Declared variables are required. If one may be absent, type it `?T` and pass
  `null` explicitly. There is no "optional".
- Do not guess types. Find the real type: add `\PHPStan\dumpType($data)` (or
  `\PHPStan\dumpType(get_defined_vars())`) just before the `view()` call, run
  `vendor/bin/phpstan analyse <controller>`, read the dumped array shape, then
  remove the dump. Or run `php artisan bladestan:generate-signatures`, which does
  this across the whole app for you.
- Use fully-qualified class names, so the template needs no `use` import.
- Write valid PHPDoc types. Some forms `dumpType` prints cannot be written back
  verbatim, such as a template placeholder (`TModel (class ..., argument)`) or an
  accessory type (`hasOffsetValue(...)`); simplify these to a concrete type. A
  type Bladestan cannot parse is reported against the template that declares it
  and never affects any other result.
- `@include` partials read the including template's scope, exactly as they do at
  runtime. A partial declares in its own signature every variable it uses; scope
  travels one level per signature, so if a partial forwards a variable to a
  deeper `@include` without using it, declare that variable too.
- Most component templates (Blade and Livewire) need no signature. `$slot`,
  `$attributes`, `@props` variables, and the public members of the component
  class are typed automatically. Add a signature in only two cases:
  - A prop needs a better type than its default value gives it. A prop without a
    default is `mixed` until you declare it: `@var \App\Models\User $user`.
  - The view's name does not match its component class, so Bladestan cannot
    connect the two. For example, `App\View\Components\Redirect` is expected to
    render `components.redirect`; if its `render()` returns `kiosk.redirect`
    instead, name the class in the signature of `kiosk/redirect.blade.php`:

        @php
        /**
         * @bladestan-signature
         * @bladestan-component \App\View\Components\Redirect
         */
        @endphp

- Verify with `vendor/bin/phpstan analyse`, which reports against the
  `.blade.php` file and line.
@endverbatim
