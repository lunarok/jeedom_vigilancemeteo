<?php
/* This file is part of Jeedom.
 *
 * Jeedom is free software: you can redistribute it and/or modify
 * it under the terms of the GNU General Public License as published by
 * the Free Software Foundation, either version 3 of the License, or
 * (at your option) any later version.
 *
 * Jeedom is distributed in the hope that it will be useful,
 * but WITHOUT ANY WARRANTY; without even the implied warranty of
 * MERCHANTABILITY or FITNESS FOR A PARTICULAR PURPOSE. See the
 * GNU General Public License for more details.
 *
 * You should have received a copy of the GNU General Public License
 * along with Jeedom. If not, see <http://www.gnu.org/licenses/>.
 */

if (!isConnect('admin')) {
  throw new Exception('{{401 - Accès non autorisé}}');
}
?>

<div class="row" style="text-align: center; margin-top: 10px; margin-bottom: 10px;">
  <input id="searchCityInput" type="text" class="form-control" placeholder="{{Entrez la ville (ou le code postal)}}" style="width: 60%;">
</div>
<div class="row" id="searchCityResults"></div>

<script>
(function () {
  var request = null;
  var timer = null;

  function search(_city) {
    request = $.ajax({
      type: 'POST',
      url: 'plugins/vigilancemeteo/core/ajax/vigilancemeteo.ajax.php',
      data: { action: 'searchCity', city: _city },
      dataType: 'json',
      global: false,
      success: function (data) {
        if (data.state != 'ok') {
          $('#searchCityResults').text(data.result);
          return;
        }
        var list = $('<div id="SearchResult" class="list-group">');
        JSON.parse(data.result).forEach(function (ville) {
          $('<a href="#" class="list-group-item">').text(ville.nomAffiche).on('click', function () {
            $('#mfVilleNom').val(ville.nomAffiche);
            $('#mfVilleId').val(ville.id);
            $('#md_modal').dialog('close');
            return false;
          }).appendTo(list);
        });
        $('#searchCityResults').empty().append(list);
      }
    });
  }

  $('#searchCityInput').on('keyup', function () {
    var city = $(this).val().trim();
    clearTimeout(timer);
    if (request) {
      request.abort();
    }
    if (city.length > 1) {
      timer = setTimeout(function () { search(city); }, 300);
    }
  });
})();
</script>
