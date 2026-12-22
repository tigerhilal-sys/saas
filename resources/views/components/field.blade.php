@props(['name', 'label', 'type' => 'text', 'value' => null, 'required' => false])
<div class="field">
  <label for="f-{{ $name }}">{{ $label }}</label>
  <input id="f-{{ $name }}" name="{{ $name }}" type="{{ $type }}" value="{{ $type === 'password' ? '' : old($name, $value) }}" @required($required) {{ $attributes }}>
  @error($name)<span class="error-text">{{ $message }}</span>@enderror
</div>
