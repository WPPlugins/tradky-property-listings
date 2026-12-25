(function (wp) {
  if (!wp || !wp.blocks || !wp.element || !wp.components) return;
  var e = wp.element.createElement;
  var labels = {listings:'Tradky Listings',search:'Tradky Property Search',agents:'Tradky Agents'};
  Object.keys(labels).forEach(function (id) {
    wp.blocks.registerBlockType('tradky-listings/' + id, {
      apiVersion:3,title:labels[id],category:'widgets',icon:'building',
      edit:function () { return e(wp.components.Placeholder,{label:labels[id]},'This block uses the site’s live property data. Preview the page to see it.'); },
      save:function () { return null; }
    });
  });
})(window.wp);
