@if($errors->any())
    <div class="banner funding-section" role="alert">
        <ul>
            @foreach($errors->all() as $error)<li>{{ $error }}</li>@endforeach
        </ul>
    </div>
@endif
